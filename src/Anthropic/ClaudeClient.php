<?php

namespace Ekumanov\ClaudeReply\Anthropic;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Messages\CodeExecutionTool20260521;
use Anthropic\Messages\Message;
use Anthropic\Messages\ToolUseBlock;
use Anthropic\Messages\WebSearchTool20260209;
use Ekumanov\ClaudeReply\Context\Attachment;
use Ekumanov\ClaudeReply\Context\Attachments;
use Ekumanov\ClaudeReply\Search\ForumTools;
use Ekumanov\ClaudeReply\Settings\ApiKey;
use Ekumanov\ClaudeReply\Settings\SettingsRepository;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use Throwable;
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\Psr18Client as SymfonyPsr18Client;

/**
 * Thin wrapper over the Anthropic Messages API for the one reply this
 * extension generates.
 *
 * Deliberately non-streaming: this runs in a queue worker with nobody
 * watching, so there is no partial output to display and blocking calls are
 * simpler to reason about. `max_tokens` stays well under the level where the
 * SDK would need streaming to dodge HTTP timeouts, and the request timeout is
 * raised to cover a slow thinking turn.
 *
 * One reply is often more than one call. Two things extend a turn, and both
 * are continuations of the same turn rather than new ones: `pause_turn`, where
 * the API suspended a long-running turn and waits to be handed it back, and
 * `tool_use`, where it is waiting on a forum lookup this process has to
 * perform. {@see reply()} owns that loop and its bounds.
 *
 * Caching is scoped to a single turn, never across replies. Across replies it
 * would lose money: forum mentions arrive minutes or hours apart, far outside
 * the five-minute TTL, so the 1.25x write would almost never be read back at
 * 0.1x. Within a turn the arithmetic inverts — the calls are seconds apart and
 * the prefix is identical because we only append — so the context carries a
 * breakpoint whenever a tool could extend the turn. {@see firstMessage()}.
 *
 * Not final only so the job's tests can stand in for the API.
 */
class ClaudeClient
{
    /**
     * Wall-clock ceiling for one API call. Thinking turns are slow, and a turn
     * that runs a couple of web searches is slower still. Enforced by the
     * transport built in {@see transporter()} — passing it to the SDK as a
     * request option does nothing.
     */
    private const TIMEOUT_SECONDS = 300.0;

    /**
     * Wall-clock ceiling for the whole exchange, continuations included.
     *
     * Without this a turn that paused twice could spend 3x TIMEOUT_SECONDS and
     * be killed by the queue mid-publish. GenerateReplyJob also passes its own
     * deadline, which wins when the steps before the turn were slow.
     */
    private const TOTAL_BUDGET_SECONDS = 340.0;

    /** Time allowed for pricing the attachments, one count_tokens call each. */
    private const MEASURE_SECONDS = 30.0;

    /** Wall-clock ceiling for one count_tokens call. */
    private const COUNT_SECONDS = 30.0;

    /** Pause before the one retry in {@see withRetry()}, unless the API names its own. */
    private const RETRY_DELAY_SECONDS = 1.0;

    /** The longest pause worth making when the API names one. */
    private const MAX_RETRY_DELAY_SECONDS = 15.0;

    /**
     * The same two ceilings when the code-execution sandbox is on.
     *
     * Making something in the sandbox is slow in a way a text reply is not:
     * the model writes a program, runs it, reads the output, fixes it and runs
     * it again, all inside one API call when it can. A five-minute piece of
     * music took longer than the text budget allows. Both are cut short by
     * the job's deadline when less than this is left.
     */
    private const SANDBOX_TIMEOUT_SECONDS = 480.0;

    private const SANDBOX_TOTAL_BUDGET_SECONDS = 600.0;

    /** Result block types that mean the sandbox ran something. */
    private const SANDBOX_RESULT_TYPES = [
        'bash_code_execution_tool_result',
        'text_editor_code_execution_tool_result',
        'code_execution_tool_result',
    ];

    /**
     * Never start a continuation with less than this much budget left — an
     * API call given ten seconds is a wasted API call.
     */
    private const MIN_CONTINUATION_SECONDS = 45.0;

    /**
     * Floor under the call backstop; see {@see maxCalls()} for the rest.
     *
     * Enough on its own for a turn with no client tools, where the only thing
     * that can extend it is a pause.
     */
    private const CALL_FLOOR = 6;

    public function __construct(
        private readonly ApiKey $apiKey,
        private readonly SettingsRepository $settings,
        private readonly SystemPrompt $systemPrompt,
        private readonly ForumTools $forumTools,
    ) {}

    /**
     * Ask the API how large the assembled prompt actually is.
     *
     * The context builder walks the thread on a deliberately pessimistic
     * character heuristic; this is the authoritative number, used to refuse
     * an over-budget request before it is billed.
     *
     * @param float|null $deadline microtime() by which it must have answered
     */
    public function countTokens(string $forumTitle, string $botName, string $context, ?Attachments $attachments = null, ?float $deadline = null): int
    {
        return $this->withRetry(self::COUNT_SECONDS, $deadline, fn (Client $client, array $options) => $client->messages->countTokens(
            messages: [['role' => 'user', 'content' => $this->firstMessage($context, false, $attachments)]],
            model: $this->settings->model(),
            system: $this->systemPrompt->build($forumTitle, $botName),
            thinking: ['type' => 'adaptive'],
            requestOptions: $options,
        )->inputTokens);
    }

    /**
     * Make a short, unbilled request, trying once more if it failed in passing.
     *
     * The retry is made here rather than by the SDK, which waits out a
     * retry-after header of any length and so cannot be held to a deadline.
     *
     * @template T
     * @param callable(Client, array<string, mixed>): T $request
     * @return T
     */
    private function withRetry(float $maxSeconds, ?float $deadline, callable $request): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            // The SDK's request option is advisory (see transporter()), so the
            // same figure goes to the transport, which is what enforces it.
            $timeout = min($maxSeconds, $deadline === null ? INF : $deadline - microtime(true));

            if ($timeout <= 0) {
                throw new RuntimeException('claude-reply: no time left for this request');
            }

            try {
                return $request($this->client($timeout), ['timeout' => $timeout, 'maxRetries' => 0]);
            } catch (APIException $e) {
                $header = $e->response?->getHeaderLine('retry-after') ?? '';
                $delay  = is_numeric($header) ? max(self::RETRY_DELAY_SECONDS, (float) $header) : self::RETRY_DELAY_SECONDS;

                if ($attempt > 1
                    || ! self::isTransient($e)
                    || $delay > self::MAX_RETRY_DELAY_SECONDS
                    || ($deadline !== null && microtime(true) + $delay >= $deadline)) {
                    throw $e;
                }

                usleep((int) ($delay * 1_000_000));
            }
        }
    }

    /** Worth one more try: no answer at all, a rate limit, or their side failing. */
    private static function isTransient(APIException $e): bool
    {
        return ! $e instanceof APIStatusException
            || in_array($e->status, [408, 409, 429], true)
            || $e->status >= 500;
    }

    /**
     * Measure each uploaded file and keep the ones that fit the budget.
     *
     * One count per file rather than one for the lot: the API rejects a whole
     * request over a single unreadable PDF, and measuring them apart both
     * isolates that file and says what each one costs. A file whose count
     * fails is left out and the model is told it could not be read.
     *
     * @param int        $baseTokens  the count for the same request without files
     * @param float|null $jobDeadline microtime() the whole job's API work must end by
     */
    public function fitAttachments(Attachments $attachments, string $forumTitle, string $botName, string $context, int $baseTokens, int $budget, ?float $jobDeadline = null): Attachments
    {
        if ($attachments->files === []) {
            return $attachments;
        }

        // Up to 10 files at up to 2×30s each would otherwise come straight out
        // of the job's timeout before the turn's own budget even starts. Each
        // count gets only what is left of this, so the last one can't overrun.
        $deadline = min(microtime(true) + self::MEASURE_SECONDS, $jobDeadline ?? INF);

        return $attachments->withinBudget(function (Attachment $file) use ($forumTitle, $botName, $context, $baseTokens, $deadline): ?int {
            try {
                return max(0, $this->countTokens($forumTitle, $botName, $context, new Attachments([$file]), $deadline) - $baseTokens);
            } catch (Throwable) {
                return null;
            }
        }, $budget, $deadline);
    }

    /**
     * The models this key can call, newest first.
     *
     * Returned as plain arrays rather than SDK objects because the only caller
     * serialises straight to JSON for the admin dropdown. `maxTokens` comes
     * along so the UI can tell an admin that their `max_tokens` exceeds what
     * the chosen model accepts, and the effort flag because not every model
     * supports the `effort` parameter this extension sends.
     *
     * @return list<array{id: string, name: string, maxTokens: int|null, maxInputTokens: int|null, effort: bool}>
     */
    public function listModels(): array
    {
        $timeout = 20.0;

        $page = $this->client($timeout)->models->list(
            limit: 100,
            requestOptions: ['timeout' => $timeout],
        );

        $models = [];

        // getItems(), not foreach: iterating a Page yields successive *pages*
        // and walks the whole cursor, which would turn one request into as many
        // as the account has models.
        foreach ($page->getItems() as $model) {
            $models[] = [
                'id' => $model->id,
                'name' => $model->displayName,
                'maxTokens' => $model->maxTokens,
                'maxInputTokens' => $model->maxInputTokens,
                'effort' => $model->capabilities?->effort->supported ?? false,
            ];
        }

        return $models;
    }

    /**
     * Generate one reply, continuing the turn for as long as it needs.
     *
     * Neither `pause_turn` nor `tool_use` is a finished response. The first
     * means the API suspended a long-running turn and will resume it if handed
     * the assistant content straight back; the second means it is waiting on a
     * forum lookup only this process can do. Treating either as final
     * publishes whatever preamble had been written first, which is typically a
     * sentence of throat-clearing rather than an answer.
     *
     * Continuations are bounded three ways — call count, total wall clock, and
     * a floor under what is left — because either can repeat. The two stop
     * reasons part company at the bound: a paused turn can simply be abandoned
     * and reported unfinished, but a turn waiting on tools cannot, because the
     * API requires a `tool_result` for every `tool_use` block. Those calls are
     * declined and the turn gets one final call to answer without them.
     *
     * Where the turn is still unfinished at the end, `stopReason` says so and
     * the caller refuses to publish it — see {@see ReplyResult::isIncomplete()}.
     *
     * @param float|null $jobDeadline microtime() to be done by; the one last call
     *                                a turn waiting on tools gets may pass it by 30s
     */
    public function reply(string $forumTitle, string $botName, string $context, int $discussionId, ?Attachments $attachments = null, ?float $jobDeadline = null): ReplyResult
    {
        $tools      = [];
        $forumTools = $this->forumTools->enabled();
        $sandbox    = $this->settings->codeExecutionEnabled();

        if ($this->settings->webSearchEnabled()) {
            $tools[] = WebSearchTool20260209::with(
                maxUses: $this->settings->webSearchMaxUses(),
            );
        }

        if ($forumTools) {
            foreach ($this->forumTools->definitions() as $definition) {
                $tools[] = $definition;
            }
        }

        if ($sandbox) {
            $tools[] = CodeExecutionTool20260521::with();
        }

        $maxCalls   = $this->maxCalls($forumTools);
        $system     = $this->systemPrompt->build($forumTitle, $botName, $forumTools, $sandbox);
        $messages   = [['role' => 'user', 'content' => $this->firstMessage($context, $tools !== [], $attachments)]];
        $perCall    = $sandbox ? self::SANDBOX_TIMEOUT_SECONDS : self::TIMEOUT_SECONDS;
        $deadline   = min(
            microtime(true) + ($sandbox ? self::SANDBOX_TOTAL_BUDGET_SECONDS : self::TOTAL_BUDGET_SECONDS),
            $jobDeadline ?? INF,
        );

        /**
         * The sandbox the turn is running in. A continuation sent without it
         * gets a fresh, empty container, and every file made so far is lost.
         */
        $container = null;

        /** @var list<string> Every text fragment of the turn, in order. */
        $parts = [];

        /** @var list<string> Files the sandbox handed back, in order. */
        $fileIds = [];

        $calls         = 0;
        $inputTokens   = 0;
        $outputTokens  = 0;
        $cacheRead     = 0;
        $cacheCreation = 0;
        $webSearches   = 0;
        $forumSearches = 0;

        $call = function (float $timeout) use (&$messages, $system, $tools, &$container, &$fileIds, &$calls, &$inputTokens, &$outputTokens, &$cacheRead, &$cacheCreation, &$webSearches): Message {
            $message = $this->client($timeout)->messages->create(
                container: $container,
                maxTokens: $this->settings->maxTokens(),
                messages: $messages,
                model: $this->settings->model(),
                outputConfig: ['effort' => $this->settings->effort()],
                system: $system,
                thinking: ['type' => 'adaptive'],
                tools: $tools === [] ? null : $tools,
                // No SDK retries. Each one gets the full per-call timeout
                // again and honours retry-after without an upper bound, so
                // they could carry the turn past the job's own timeout — the
                // queue then kills the worker with the spend unrecorded. A
                // failed reply is recorded and the member can simply ask again.
                requestOptions: ['timeout' => $timeout, 'maxRetries' => 0],
            );

            // Usage is per call, so every counter is a running total. The
            // spend ledger has to bill the whole turn, not just its last leg.
            $calls++;
            $inputTokens   += $message->usage->inputTokens;
            $outputTokens  += $message->usage->outputTokens;
            $cacheRead     += $message->usage->cacheReadInputTokens ?? 0;
            $cacheCreation += $message->usage->cacheCreationInputTokens ?? 0;
            $webSearches   += $message->usage->serverToolUse?->webSearchRequests ?? 0;

            $container = $message->container?->id ?? $container;

            foreach ($this->outputFileIds($message) as $id) {
                $fileIds[] = $id;
            }

            return $message;
        };

        $message = null;

        try {
            while (true) {
                $message = $call(min($perCall, max(1.0, $deadline - microtime(true))));

                // Text written in a leg that ends by asking for a forum lookup
                // is the "let me check earlier threads" preamble, not part of
                // the answer — the answer is written after the results come
                // back. Keeping it published that sentence at the top of the
                // reply, fused onto the next leg's first word. Pause legs are
                // different: the seam falls mid-answer, so they are kept.
                if ($message->stopReason !== 'tool_use') {
                    $this->collectText($message, $parts);
                }

                $continuing = $message->stopReason === 'pause_turn' || $message->stopReason === 'tool_use';

                if (! $continuing) {
                    break;
                }

                if ($calls >= $maxCalls
                    || $deadline - microtime(true) < self::MIN_CONTINUATION_SECONDS) {
                    // Out of budget. A paused turn is simply unfinished, but a
                    // turn waiting on tools cannot be left that way: the API
                    // requires a result for every tool_use block, so the calls
                    // are answered with a refusal and the turn is given one
                    // last chance to write an answer without them.
                    if ($message->stopReason !== 'tool_use') {
                        break;
                    }

                    $refusals = $this->refuseCalls($message);

                    if ($refusals === []) {
                        break;
                    }

                    $messages[] = ['role' => 'assistant', 'content' => $message->content];
                    $messages[] = ['role' => 'user', 'content' => $this->withRollingBreakpoint($messages, $refusals)];

                    $message = $call(min($perCall, max(30.0, $deadline - microtime(true))));

                    $this->collectText($message, $parts);

                    break;
                }

                // Hand the turn back. For a pause that is the assistant content
                // verbatim — anything dropped or reordered reads to the model as
                // an edit of its own output. For tool use it is that same content
                // followed by one user message carrying a result for EVERY
                // tool_use block; splitting them across messages, or omitting one,
                // is a protocol error.
                $messages[] = ['role' => 'assistant', 'content' => $message->content];

                if ($message->stopReason === 'tool_use') {
                    $results = [];

                    foreach ($this->toolCalls($message) as $block) {
                        // Counted only when actually performed: a refused call
                        // costs a round trip but reads nothing, and the ledger
                        // column means "lookups done", not "lookups asked for".
                        if ($forumSearches >= $this->settings->forumSearchMaxUses()) {
                            $results[] = [
                                'type' => 'tool_result',
                                'toolUseID' => $block->id,
                                'content' => 'You have used the forum tools as many times as this reply '
                                    .'allows. Answer with what you already have.',
                            ];

                            continue;
                        }

                        $results[] = [
                            'type' => 'tool_result',
                            'toolUseID' => $block->id,
                            'content' => $this->forumTools->run($block->name, $block->input, $discussionId),
                        ];

                        $forumSearches++;
                    }

                    if ($results === []) {
                        // stop_reason said tool_use but nothing in the content was
                        // a call we own. Continuing would send a user message with
                        // no results, which the API rejects — stop instead and let
                        // the caller see the unfinished stop reason.
                        array_pop($messages);
                        break;
                    }

                    $messages[] = ['role' => 'user', 'content' => $this->withRollingBreakpoint($messages, $results)];
                }
            }
        } catch (Throwable $e) {
            if ($calls === 0) {
                throw $e; // nothing billed; the plain failure is the whole story
            }

            throw new UnfinishedTurnException(new ReplyResult(
                text: '',
                model: $message?->model ?? $this->settings->model(),
                stopReason: null,
                apiCalls: $calls,
                inputTokens: $inputTokens,
                outputTokens: $outputTokens,
                cacheReadInputTokens: $cacheRead,
                cacheCreationInputTokens: $cacheCreation,
                webSearchRequests: $webSearches,
                forumSearches: $forumSearches,
                fileIds: $fileIds,
            ), $e);
        }

        return new ReplyResult(
            text: trim(implode('', $parts)),
            model: $message->model,
            stopReason: $message->stopReason,
            apiCalls: $calls,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            cacheReadInputTokens: $cacheRead,
            cacheCreationInputTokens: $cacheCreation,
            webSearchRequests: $webSearches,
            forumSearches: $forumSearches,
            fileIds: $fileIds,
        );
    }

    /**
     * The backstop on how many calls one reply may cost.
     *
     * Derived, not fixed, because a constant here has already overruled the
     * setting once: at four it capped the lookup budget at three no matter
     * what an admin configured, and the setting quietly meant nothing. Any
     * fixed number does that again the moment somebody raises the budget past
     * it, so the backstop tracks the budget instead — the configured lookups,
     * plus room for the call that writes the answer and one to spare.
     *
     * It stays a backstop rather than becoming the limit. The bound that
     * actually protects the queue is TOTAL_BUDGET_SECONDS: a wall clock is a
     * truer measure of a runaway turn than a count of calls, and it is the one
     * that has to fit inside the job's own timeout.
     */
    private function maxCalls(bool $forumTools): int
    {
        if (! $forumTools) {
            return self::CALL_FLOOR;
        }

        return max(self::CALL_FLOOR, $this->settings->forumSearchMaxUses() + 2);
    }

    /**
     * The opening user message, with a cache breakpoint when tools are on.
     *
     * The class docblock explains why nothing is cached *between* replies. A
     * single reply is a different matter once tools exist: a turn that
     * searches, reads and then answers is three calls seconds apart, each
     * resending the whole context, and the prefix is identical every time
     * because we only ever append. Writing the breakpoint costs 1.25x once and
     * every later call in the turn reads it at 0.1x, so it pays for itself
     * from the second call onward and loses about a quarter of the context's
     * input cost on a reply that turns out to need only one.
     *
     * Hence the condition: breakpoint only when some tool could extend the
     * turn. With no tools at all a reply is always one call and the write
     * would be pure loss. `api_calls` in the ledger is what says whether that
     * bet is paying off in practice.
     *
     * Uploaded files, when there are any, go in front of the discussion text
     * as their own blocks ({@see Attachments::blocks()}), so the breakpoint on
     * the discussion covers them too — and a turn with a PDF in it is exactly
     * the turn where re-sending the prefix at full price hurts most.
     *
     * @return string|list<array<string, mixed>>
     */
    private function firstMessage(string $context, bool $cacheable, ?Attachments $attachments = null): string|array
    {
        $files = $attachments?->blocks() ?? [];

        if (! $cacheable && $files === []) {
            return $context;
        }

        $text = ['type' => 'text', 'text' => $context];

        if ($cacheable) {
            $text['cacheControl'] = ['type' => 'ephemeral'];
        }

        return [...$files, $text];
    }

    /**
     * Put a cache breakpoint on the newest tool results, and take it off the
     * previous ones.
     *
     * The opening context carries its own breakpoint ({@see firstMessage()}),
     * but everything appended after it — each lookup's results, and the web
     * search results inside the assistant turns — used to be resent at full
     * price on every later call of the turn. A second breakpoint that moves to
     * the end of each tool-result message makes the whole conversation so far
     * a cache read on the next call. Only the newest is kept: the API allows
     * four breakpoints per request, and the lookback from the newest one finds
     * the entry the previous call wrote.
     *
     * @param list<array<string, mixed>> $messages   the conversation so far (modified: older tool-result breakpoints are removed)
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    private function withRollingBreakpoint(array &$messages, array $results): array
    {
        foreach ($messages as $i => $msg) {
            if ($i === 0 || $msg['role'] !== 'user' || ! is_array($msg['content'])) {
                continue;
            }

            foreach ($msg['content'] as $j => $block) {
                if (is_array($block) && isset($block['cacheControl'])) {
                    unset($messages[$i]['content'][$j]['cacheControl']);
                }
            }
        }

        $results[array_key_last($results)]['cacheControl'] = ['type' => 'ephemeral'];

        return $results;
    }

    /**
     * The tool calls in a message that this extension is responsible for.
     *
     * Server-side tools arrive as `server_tool_use` blocks and are Anthropic's
     * to run, not ours; answering one would be wrong. Matching on the block
     * type and then on our own tool names keeps the two apart even if a future
     * server tool starts sharing the block type.
     *
     * @return list<ToolUseBlock>
     */
    private function toolCalls(Message $message): array
    {
        $names = [ForumTools::SEARCH, ForumTools::READ];
        $calls = [];

        foreach ($message->content as $block) {
            if ($block instanceof ToolUseBlock && in_array($block->name, $names, true)) {
                $calls[] = $block;
            }
        }

        return $calls;
    }

    /**
     * Results that decline every pending call, for the out-of-budget path.
     *
     * @return list<array<string, mixed>>
     */
    private function refuseCalls(Message $message): array
    {
        $results = [];

        foreach ($this->toolCalls($message) as $block) {
            $results[] = [
                'type' => 'tool_result',
                'toolUseID' => $block->id,
                'content' => 'This reply has run out of time for forum lookups. '
                    .'Write your answer now with what you already know.',
            ];
        }

        return $results;
    }

    /**
     * Append the text blocks of one message to the turn's parts, in order,
     * neither trimmed nor joined.
     *
     * `content` is a heterogeneous list — with thinking on it also carries
     * thinking blocks (empty-texted by default), and with web search enabled
     * it carries server-tool-use and search-result blocks. Only `text` blocks
     * are the reply.
     *
     * The caller joins these with NOTHING, not a newline. A plain answer
     * arrives as a single text block, but a cited one — which is what web
     * search produces — is split at every citation boundary into contiguous
     * prose fragments that already carry their own spacing:
     *
     *     "…rated power output of " / "11 W x 2" / ", for a total of 22 watts."
     *
     * Joining those with "\n" injects line breaks mid-sentence, which Markdown
     * then renders as visibly broken text in the posted reply.
     *
     * Which is also why the parts are returned raw and the trim happens once,
     * after the whole turn is assembled: a paused turn splits the reply across
     * several messages, and that seam lands mid-sentence exactly as a citation
     * boundary does. Trimming per message would eat the space either side of
     * it and fuse two words together.
     *
     * @param list<string> $parts the turn's text so far (modified)
     */
    private function collectText(Message $message, array &$parts): void
    {
        foreach ($message->content as $block) {
            $type = $this->field($block, 'type');

            // Narration written before or between sandbox runs ("Let me write
            // the generator…", "That ran 40 seconds short, extending the
            // coda…") is working notes, not the reply. The answer is what
            // comes after the last run, so each run starts the reply over.
            if (in_array($type, self::SANDBOX_RESULT_TYPES, true)) {
                $parts = [];

                continue;
            }

            if ($type !== 'text') {
                continue;
            }

            $text = $this->field($block, 'text');

            if (is_string($text) && $text !== '') {
                $parts[] = $text;
            }
        }
    }

    /**
     * Files API ids of the files one message's sandbox runs handed back.
     *
     * The sandbox gives each command an empty `$OUTPUT_DIR`; whatever is at
     * its top level when the command finishes is captured and listed as
     * `{type, file_id}` entries in the result's `content`. Files written
     * anywhere else stay in the container and are never seen here — which is
     * why the system prompt tells the model where to put them.
     *
     * @return list<string>
     */
    private function outputFileIds(Message $message): array
    {
        $ids = [];

        foreach ($message->content as $block) {
            if (! in_array($this->field($block, 'type'), self::SANDBOX_RESULT_TYPES, true)) {
                continue;
            }

            $result = $this->field($block, 'content');
            $outputs = $this->field($result, 'content');

            if (! is_array($outputs)) {
                continue; // an error result, or a file-view result
            }

            foreach ($outputs as $output) {
                $id = $this->field($output, 'fileID') ?? $this->field($output, 'file_id');

                if (is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Download one sandbox file, with its name.
     *
     * @param float|null $deadline microtime() by which it must be here
     * @return array{name: string, bytes: string, size: int}
     */
    public function downloadFile(string $fileId, ?float $deadline = null): array
    {
        $betas = ['files-api-2025-04-14'];

        $meta  = $this->withRetry(60.0, $deadline, fn (Client $client, array $options) => $client->beta->files->retrieveMetadata($fileId, betas: $betas, requestOptions: $options));
        $bytes = $this->withRetry(60.0, $deadline, fn (Client $client, array $options) => $client->beta->files->download($fileId, betas: $betas, requestOptions: $options));

        return ['name' => (string) $meta->filename, 'bytes' => $bytes, 'size' => (int) $meta->sizeBytes];
    }

    /** Read a field off an SDK object or a plain array alike. */
    private function field(mixed $from, string $name): mixed
    {
        if (is_array($from)) {
            return $from[$name] ?? null;
        }

        if (is_object($from)) {
            try {
                return $from->{$name} ?? null;
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function client(float $timeoutSeconds): Client
    {
        $key = $this->apiKey->get();

        if ($key === null) {
            throw new RuntimeException('claude-reply: no Anthropic API key configured');
        }

        return new Client(
            apiKey: $key,
            requestOptions: ['transporter' => $this->transporter($timeoutSeconds)],
        );
    }

    /**
     * An HTTP client that will actually wait for a slow reply.
     *
     * The SDK's `timeout` request option is advisory and nothing in the SDK
     * reads it — its own docblock says so: "the timeout is enforced by the
     * caller-supplied transport". Supply no transport and PSR-18 discovery
     * picks one whose default comes from PHP's `default_socket_timeout`, which
     * ships as 60 seconds. A reply that takes longer than that dies with a
     * connection error, and this extension routinely takes longer: thinking
     * plus a couple of server-side web searches on a technical question runs
     * well past a minute. It failed at exactly 61s, twice, which is what sent
     * us looking here.
     *
     * So the transport is constructed explicitly rather than discovered. It
     * costs nothing when the request is quick, and it is the difference between
     * "web search is enabled" and "web search works".
     *
     * Falls back to raising `default_socket_timeout` for the call when neither
     * supported client is installed — cruder, and global for the process, but a
     * queue worker doing one thing at a time can live with it, and it beats
     * inheriting a minute.
     *
     * Built per call rather than once, because the ceiling is not the same for
     * every request: a token count wants seconds, a reply wants minutes, and a
     * continuation wants only what is left of the turn's budget.
     */
    private function transporter(float $timeoutSeconds): ?ClientInterface
    {
        $seconds = (int) ceil($timeoutSeconds);

        if (class_exists(SymfonyPsr18Client::class) && class_exists(SymfonyHttpClient::class)) {
            return new SymfonyPsr18Client(SymfonyHttpClient::create([
                'timeout' => $timeoutSeconds,
                'max_duration' => $timeoutSeconds,
            ]));
        }

        if (class_exists(GuzzleClient::class)) {
            return new GuzzleClient([
                'timeout' => $timeoutSeconds,
                'connect_timeout' => 10.0,
            ]);
        }

        if ((int) ini_get('default_socket_timeout') < $seconds) {
            ini_set('default_socket_timeout', (string) $seconds);
        }

        return null;
    }
}
