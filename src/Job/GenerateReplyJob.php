<?php

namespace Ekumanov\ClaudeReply\Job;

use Carbon\Carbon;
use Ekumanov\ClaudeReply\Access\SourceRecheck;
use Ekumanov\ClaudeReply\Access\TriggerRecheck;
use Ekumanov\ClaudeReply\Anthropic\ClaudeClient;
use Ekumanov\ClaudeReply\Anthropic\ReplyResult;
use Ekumanov\ClaudeReply\Anthropic\UnfinishedTurnException;
use Ekumanov\ClaudeReply\BotAccount;
use Ekumanov\ClaudeReply\Context\AttachmentResolver;
use Ekumanov\ClaudeReply\Context\ContextBuilder;
use Ekumanov\ClaudeReply\PostPublisher;
use Ekumanov\ClaudeReply\Reply\GeneratedFiles;
use Ekumanov\ClaudeReply\Reply\MentionSanitizer;
use Ekumanov\ClaudeReply\ReplyLog;
use Ekumanov\ClaudeReply\Settings\SettingsRepository;
use Flarum\Post\CommentPost;
use Flarum\Queue\AbstractJob;
use Flarum\Settings\SettingsRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Background worker — build the context, call the API once, post the reply.
 *
 * Single-attempt by design ($tries = 1). A retry would re-bill a full request
 * and, worse, could double-post if the failure happened after publish. On any
 * failure the audit row records why and the job stops; the human can just
 * mention the bot again.
 *
 * The job carries only the ReplyLog id. Everything else is re-read at run
 * time, so a post edited or deleted between mention and pickup is handled on
 * current state rather than a stale serialized model.
 */
class GenerateReplyJob extends AbstractJob
{
    /** @var int No retries — see class docblock. */
    public int $tries = 1;

    /**
     * @var int Wall-clock cap. The queue kills the worker here, with the spend
     *          unrecorded and nothing posted, so the two deadlines below keep
     *          every step inside it however slow the ones before it were.
     */
    public int $timeout = 720;

    /**
     * Seconds from the start by which the API turn must be over: room for the
     * longest one (600s with the sandbox on) after a normal start. Slow counts
     * and file downloads come out of the turn, not out of the publish.
     */
    private const MODEL_SECONDS = 620;

    /** Seconds from the start after which no generated file is fetched or rendered. */
    private const FILES_SECONDS = 700;

    public function __construct(public readonly int $logId) {}

    public function handle(
        ContextBuilder $contextBuilder,
        ClaudeClient $claude,
        PostPublisher $publisher,
        BotAccount $bot,
        MentionSanitizer $sanitizer,
        SettingsRepository $settings,
        SettingsRepositoryInterface $rawSettings,
        LoggerInterface $log,
        GeneratedFiles $files,
        AttachmentResolver $resolver,
        TriggerRecheck $recheck,
        SourceRecheck $sources,
    ): void {
        $row = ReplyLog::find($this->logId);

        if ($row === null || $row->status !== ReplyLog::STATUS_PENDING) {
            return; // deleted, or already handled
        }

        try {
            $this->run($row, $contextBuilder, $claude, $publisher, $bot, $sanitizer, $settings, $rawSettings, $log, $files, $resolver, $recheck, $sources);
        } catch (Throwable $e) {
            // A turn that failed partway was still billed for the calls that
            // completed. Recording them keeps the ledger honest and — because
            // the caps count a failed row only when it carries token usage —
            // keeps an API incident from making every mention free.
            if ($e instanceof UnfinishedTurnException) {
                $this->recordUsage($row, $e->partial);
            }

            $this->markFailed($row, substr($e->getMessage(), 0, 250));

            $log->error('claude-reply: generation failed', [
                'log_id' => $row->id,
                'discussion_id' => $row->discussion_id,
                'err' => $e->getMessage(),
            ]);
        }
    }

    private function run(
        ReplyLog $row,
        ContextBuilder $contextBuilder,
        ClaudeClient $claude,
        PostPublisher $publisher,
        BotAccount $bot,
        MentionSanitizer $sanitizer,
        SettingsRepository $settings,
        SettingsRepositoryInterface $rawSettings,
        LoggerInterface $log,
        GeneratedFiles $files,
        AttachmentResolver $resolver,
        TriggerRecheck $recheck,
        SourceRecheck $sources,
    ): void {
        $started = microtime(true);
        $modelDeadline = $started + self::MODEL_SECONDS;

        $botUser = $bot->get();
        if ($botUser === null) {
            $this->markFailed($row, 'bot account not found');
            return;
        }

        /** @var CommentPost|null $trigger */
        $trigger = CommentPost::find($row->trigger_post_id);

        // Deleted, hidden, held for approval, moved to another discussion,
        // or its discussion retagged/made private since the mention: nothing
        // to answer, and nothing billed yet. See TriggerRecheck.
        if (($reason = $recheck->reason($row, $trigger)) !== null) {
            $this->markSkipped($row, $reason);
            return;
        }

        // Checked before anything is billed: the publish at the end runs as
        // the bot, and a locked discussion or a tag the bot cannot reply in
        // would otherwise refuse it only after the whole turn was paid for.
        if ($trigger->discussion === null || $botUser->cannot('reply', $trigger->discussion)) {
            $this->markSkipped($row, 'bot cannot reply in this discussion');
            return;
        }

        $forumTitle = (string) ($rawSettings->get('forum_title') ?: 'this forum');
        $botName    = $botUser->display_name ?? $settings->botUsername();

        $context = $contextBuilder->build($trigger);
        $rendered = $context->render();

        // Everything below works from this snapshot, for up to minutes. Has the
        // trigger, or any post the model is shown, been withdrawn meanwhile?
        $withdrawn = fn (): ?string => $recheck->reason($row, CommentPost::find($row->trigger_post_id))
            ?? $sources->reason((int) $row->discussion_id, $context);

        $row->context_posts = count($context->posts);
        $row->model = $settings->model();
        $row->save();

        // Authoritative size check before anything is billed. The builder's
        // character heuristic is intentionally pessimistic, but a thread full
        // of CJK text or base64 blobs can still surprise it.
        $actualTokens = $claude->countTokens($forumTitle, $botName, $rendered, deadline: $modelDeadline);
        $budget = $settings->contextTokenBudget();

        if ($actualTokens > $budget * 2) {
            $this->markFailed($row, "context {$actualTokens} tokens exceeds twice the budget ({$budget})");
            $log->warning('claude-reply: context over budget, refusing', [
                'log_id' => $row->id,
                'tokens' => $actualTokens,
                'budget' => $budget,
            ]);
            return;
        }

        $attachments = $resolver->resolve($trigger, $context);

        // Loading files can take half a minute, and measuring them sends them.
        if (($reason = $withdrawn()) !== null) {
            $this->markSkipped($row, $reason);
            return;
        }

        // Each file is measured on its own, so one the API cannot read (too many
        // pages, encrypted) costs only itself, not the whole reply.
        $attachments = $claude->fitAttachments($attachments, $forumTitle, $botName, $rendered, $actualTokens, $settings->attachmentTokenBudget(), $modelDeadline);

        if (! $attachments->isEmpty()) {
            $log->info('claude-reply: uploaded files for this reply', [
                'log_id' => $row->id,
                'files' => $attachments->summary(),
                'skipped' => $attachments->skipped,
            ]);
        }

        // Measuring can take as long again. Last look before the billed request.
        if (($reason = $withdrawn()) !== null) {
            $this->markSkipped($row, $reason);
            return;
        }

        $result = $claude->reply($forumTitle, $botName, $rendered, (int) $row->discussion_id, $attachments, $modelDeadline);

        $this->recordUsage($row, $result);

        // Check stop_reason before trusting content: a refusal returns HTTP
        // 200 with empty or partial content.
        if ($result->isRefusal()) {
            $this->markFailed($row, 'model declined (stop_reason: refusal)');
            $log->warning('claude-reply: model refused', ['log_id' => $row->id]);
            return;
        }

        // Same trap, different stop reason: a turn that never finished also
        // returns 200, with whatever prose preceded the stop. Publishing that
        // posts a fragment under the bot's name.
        if ($result->isIncomplete()) {
            $this->markFailed($row, 'unfinished turn (stop_reason: '.($result->stopReason ?? 'null').')');
            $log->warning('claude-reply: model did not finish its turn', [
                'log_id' => $row->id,
                'stop_reason' => $result->stopReason,
                'api_calls' => $result->apiCalls,
            ]);
            return;
        }

        $text = trim($result->text);

        // The turn can take minutes. If the post was moved, hidden or its
        // discussion retagged or made private meanwhile, publish nothing (no
        // files either). The same if another post in the context was withdrawn:
        // the answer may quote it. The usage is already recorded: it was billed.
        if (($reason = $withdrawn()) !== null) {
            $this->markFailed($row, 'not published: '.$reason);
            $log->warning('claude-reply: a post changed during generation, reply not published', [
                'log_id' => $row->id,
                'reason' => $reason,
            ]);
            return;
        }

        // Files the sandbox made. Fetched before the empty-text check: asked
        // for "only the file", a reply that is nothing but the attachment is
        // a complete answer.
        $attached = $files->publish($result->fileIds, (int) $row->id, $started + self::FILES_SECONDS);

        if ($result->fileIds !== [] && count($attached) < count(array_unique($result->fileIds))) {
            $log->info('claude-reply: not every generated file was published', [
                'log_id' => $row->id,
                'produced' => count($result->fileIds),
                'published' => count($attached),
            ]);
        }

        if ($text === '' && $attached === []) {
            $this->markFailed($row, 'empty response');
            return;
        }

        if ($result->isTruncated()) {
            $log->warning('claude-reply: reply hit max_tokens and was truncated', [
                'log_id' => $row->id,
                'max_tokens' => $settings->maxTokens(),
            ]);
        }

        // Validate mention tokens against what the model was actually shown,
        // BEFORE the footer is appended — the footer is the admin's own text
        // and is not the model's to be held to.
        $sanitized = $sanitizer->sanitize($text, $context);

        if ($sanitized->changed()) {
            $log->warning('claude-reply: stripped mention tokens the model was not shown', [
                'log_id' => $row->id,
                'stripped' => $sanitized->summary(),
            ]);
        }

        $text = $sanitized->text;

        // After sanitising — the attachment links are ours, not the model's —
        // and before the footer, so the disclosure stays last.
        if ($attached !== []) {
            $text = trim($text."\n\n".GeneratedFiles::markdown($attached));
        }

        // Append the disclosure footer, unless the model has already written
        // one. The prompt tells it not to, and its own past posts no longer
        // arrive carrying one, but a paraphrase is still cheap to guard against
        // and a duplicate is visible to every reader.
        $footer = $settings->footer();

        if ($footer !== '' && ! str_ends_with(rtrim($text), $footer)) {
            $text .= "\n\n".$footer;
        }

        $post = $publisher->publish($row->discussion_id, $botUser, $text);

        $row->reply_post_id = $post->id;
        $row->status        = ReplyLog::STATUS_POSTED;
        $row->completed_at  = Carbon::now();
        $row->save();

        $log->info('claude-reply: posted', [
            'log_id' => $row->id,
            'discussion_id' => $row->discussion_id,
            'post_id' => $post->id,
            'in' => $result->inputTokens,
            'out' => $result->outputTokens,
            'calls' => $result->apiCalls,
            'files' => count($attached),
        ]);
    }

    private function recordUsage(ReplyLog $row, ReplyResult $result): void
    {
        $row->input_tokens                = $result->inputTokens;
        $row->output_tokens               = $result->outputTokens;
        $row->cache_read_input_tokens     = $result->cacheReadInputTokens;
        $row->cache_creation_input_tokens = $result->cacheCreationInputTokens;
        $row->web_search_requests         = $result->webSearchRequests;
        $row->forum_searches              = $result->forumSearches;
        $row->api_calls                   = $result->apiCalls;
        $row->model                       = $result->model;
        $row->save();
    }

    /**
     * NB not `fail()` — AbstractJob inherits a public `fail()` from
     * Laravel's InteractsWithQueue, and redeclaring it private is a fatal
     * error at class-load time (which PHP raises before any try/catch can
     * see it, so the symptom is a silently dead worker).
     */
    private function markFailed(ReplyLog $row, string $error): void
    {
        $row->status       = ReplyLog::STATUS_FAILED;
        $row->error        = $error;
        $row->completed_at = Carbon::now();
        $row->save();
    }

    /**
     * Skipped rows do not count against the daily cap — nothing was billed.
     */
    private function markSkipped(ReplyLog $row, string $reason): void
    {
        $row->status       = ReplyLog::STATUS_SKIPPED;
        $row->error        = $reason;
        $row->completed_at = Carbon::now();
        $row->save();
    }
}
