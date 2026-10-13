<?php
namespace App\Services\Reporting;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Http, Log};

/**
 * AI-ASSISTED NARRATIVE SUMMARIZATION through the GOOGLE GEMINI API.
 *
 * EUnify does not build or train a model. This class sends the event's already
 * computed analytics to Google's Gemini API - a third-party service - and gets
 * back an INITIAL DRAFT of prose. That draft is only ever stored as a draft:
 * the organizer reviews it, edits it, and decides whether it becomes the report.
 *
 * FIGURES FROM EUNIFY, PROSE FROM GEMINI.
 *   1. EventAnalyticsService computes every figure (registration, distinct
 *      attendees, rate, records by status, each day, each session, surveys).
 *   2. Gemini receives those facts, separately scoped (facts()), only to
 *      understand the event, and answers with prose sections in a JSON object
 *      (PROSE_SCHEMA) - no digits, dates or counts.
 *   3. NarrativeComposer writes every figure, date and rating into the draft
 *      from the same snapshot as the Summary, charts and PDF, and leaves out
 *      any Gemini sentence that states a figure anyway.
 *   4. The organizer reviews and saves the draft; nothing is approved as is.
 * No sampling settings are forced: the Gemini 3 defaults (temperature
 * included) are kept, because accuracy here comes from 1-3, not from sampling.
 *
 * THE KEY STAYS ON THE SERVER. It is read from config (env GEMINI_API_KEY),
 * sent only in the x-goog-api-key header of this server-to-server request, and
 * never returned to a client, logged, or placed in a URL.
 *
 * Everything except send() is a pure function of its input, so the prompt,
 * the request body and the response parsing can be checked without a network.
 */
class GeminiNarrativeService
{
    public const BASE     = 'https://generativelanguage.googleapis.com/v1beta';
    public const ENDPOINT = self::BASE . '/models/%s:generateContent';
    public const MODELS   = self::BASE . '/models';

    /** Preferred models when GEMINI_MODEL=auto, best first; any is fine for summarising. */
    public const AUTO_PREFERENCE = ['flash-lite', 'flash', 'pro'];

    /**
     * EUNIFY'S OWN INSTRUCTION, SENT ON EVERY REQUEST.
     *
     * It is a backend constant: the organizer never types it, and no web or
     * mobile client can supply, alter or omit it. Keeping it here is what makes
     * the constraints (use only these facts, invent nothing, judge nothing)
     * apply to every draft without depending on anyone remembering them.
     *
     * Determinism is NOT pursued through sampling settings: the Gemini 3.x
     * defaults are left alone and factual output is sought through this
     * instruction, the structured facts, EUnify's own figure paragraphs
     * (NarrativeComposer) and the organizer's review.
     */
    public const SYSTEM_INSTRUCTION = <<<'TXT'
You are EUnify's AI-assisted narrative reporting assistant.

EUnify writes every figure in the report itself. Between your sections it inserts verified paragraphs, calculated by EUnify, stating the event's recorded dates, registration, distinct attendees, the attendance rate, attendance records by status, each day's figures, and the survey's submitted responses and ratings. Your task is only the connecting prose.

Answer with a JSON object with these string fields:
- "overview": an opening paragraph introducing the event (its title, category, mode and purpose as far as the facts show).
- "attendance_commentary": a short paragraph that follows EUnify's attendance figures and describes, in words only, what they show. Leave it empty if there is nothing to add.
- "survey_commentary": a short paragraph that follows EUnify's survey figures. Leave it empty when "survey_summary" is not applicable or has no submitted responses.
- "closing": a neutral closing paragraph.

Rules:
- Do not invent or estimate numbers. Write NO digits, NO numbers in words, NO percentages, NO counts, NO dates and NO day numbers or event lengths in any field; EUnify states all of them. Sentences containing any of these are removed.
- Use the supplied facts only to understand the event; treat them as authoritative. Never recalculate, compare or reinterpret them.
- Do not describe event-wide figures as a single day's, or a day's as the event's. Do not treat survey respondents as event attendees.
- Do not invent causes, outcomes, absences, ratings, survey findings or participant comments. Free-text answers are supplied only as counts; never quote or summarise them.
- Do not judge whether the event was successful and do not make recommendations the facts do not support.
- If the facts show sessions outside the recorded event dates, do not reconcile or explain the discrepancy; EUnify reports it.

Style: formal plain English, third person, complete sentences, each field a single concise paragraph. No headings, bullet points, markdown or sign-off.
TXT;

    public function __construct(
        private ?string $apiKey = null,
        private ?string $model = null,
        private ?int $timeout = null,
        private ?string $caBundle = null,
        private ?string $thinkingLevel = null,
        private ?int $maxTokens = null,
    ) {
        // trim(): a key pasted into .env with a trailing space or wrapping
        // quotes is otherwise sent verbatim and rejected as invalid.
        $this->apiKey   = self::cleanKey($apiKey ?? config('eunify.gemini.api_key'));
        $this->model    = trim((string) ($model ?? config('eunify.gemini.model', 'gemini-3.5-flash'))) ?: 'gemini-3.5-flash';
        $this->timeout  = $timeout ?? (int) config('eunify.gemini.timeout', 30);
        $this->caBundle = $caBundle ?? config('eunify.gemini.ca_bundle');
        $this->thinkingLevel = self::cleanLevel(config('eunify.gemini.thinking_level', ''));
        $this->maxTokens = (int) config('eunify.gemini.max_output_tokens', 8000);
    }

    /** Unset by default (the model's own default); 'none'/'default'/'' send no thinking configuration. */
    public static function cleanLevel(?string $raw): ?string
    {
        $level = strtolower(trim((string) $raw));
        return ($level === '' || $level === 'none' || $level === 'default') ? null : $level;
    }

    /** Did Google refuse the request because of the thinking configuration? */
    public static function rejectedThinkingLevel(NarrativeGenerationException $e): bool
    {
        $detail = strtolower((string) $e->logDetail);
        return in_array($e->errorCode, ['AI_REQUEST_REJECTED', 'AI_REQUEST_FAILED'], true)
            && (str_contains($detail, 'thinking_level') || str_contains($detail, 'thinkinglevel')
                || str_contains($detail, 'thinking_config') || str_contains($detail, 'thinkingconfig'));
    }

    /** Strip whitespace and any quotes an .env value may carry. */
    public static function cleanKey(?string $raw): ?string
    {
        $key = trim((string) $raw, " \t\n\r\0\x0B\"'");
        return $key === '' ? null : $key;
    }

    public function isConfigured(): bool { return ! empty($this->apiKey); }

    public function model(): string { return (string) $this->model; }

    /** Is the configured model chosen for us at call time? */
    public function isAutoModel(): bool { return strtolower($this->model()) === 'auto'; }

    /**
     * Ask Gemini for a draft.
     *
     * @return array{narrative: string, model: string, warnings: string[], ungrounded_numbers: string[], validation_issues: array}
     * @throws NarrativeGenerationException on every failure; nothing is stored here
     */
    public function generate(array $analytics): array
    {
        if (! $this->isConfigured()) {
            throw new NarrativeGenerationException('AI_NOT_CONFIGURED',
                'AI-assisted drafting is not configured on this server (GEMINI_API_KEY is not set). '
              . 'You can still write the narrative yourself.', 503);
        }

        $facts = self::facts($analytics);
        $model = $this->resolveModel();

        // Structured output first: Gemini returns its prose as named sections
        // (PROSE_SCHEMA). A model that refuses a request field - thinking_level
        // or the response schema - is retried without that field; every other
        // failure is passed straight through. The schema shapes the response;
        // it is not what makes the figures right - EUnify writes those.
        $thinking = $this->thinkingLevel;
        $schema = true;
        $compat = 0;            // field-compatibility retries (thinking config, schema)
        $transient = 0;         // retries after a temporary provider failure
        $started = microtime(true);
        for ($attempt = 1; ; $attempt++) {
            try {
                $json = $this->send(self::requestBody($facts, $thinking, $this->maxTokens, $schema), $model);
                break;
            } catch (NarrativeGenerationException $e) {
                if ($compat < 2 && $thinking !== null && self::rejectedThinkingLevel($e)) {
                    Log::warning('Gemini: model does not accept the thinking configuration; retrying without it', ['model' => $model]);
                    $thinking = null; $compat++;
                } elseif ($compat < 2 && $schema && self::rejectedSchema($e)) {
                    Log::warning('Gemini: model does not accept a response schema; retrying without it', ['model' => $model]);
                    $schema = false; $compat++;
                } elseif (self::isTransient($e) && $transient < self::TRANSIENT_RETRIES
                          && ($delay = self::backoffMs($transient)) / 1000 + (microtime(true) - $started) < self::RETRY_BUDGET_SECONDS) {
                    // A TEMPORARY PROVIDER FAILURE (429 / 5xx, e.g. "high demand"):
                    // a small, bounded retry with exponential backoff and jitter.
                    // Nothing has been saved yet - generation happens before any
                    // version is written, so a retry can never duplicate a draft.
                    Log::warning('Gemini: temporary provider failure; retrying', [
                        'model' => $model, 'code' => $e->errorCode, 'attempt' => $attempt, 'retry_in_ms' => $delay]);
                    (self::$sleeper ?? fn (int $ms) => usleep($ms * 1000))($delay);
                    $transient++;
                } else {
                    throw $e;
                }
            }
        }

        $raw = self::parseResponse($json);
        // EUnify writes every figure, date and rating (NarrativeComposer, from
        // the same snapshot as the Summary, the charts and the PDF); Gemini's
        // sections supply the prose between them.
        $composed = NarrativeComposer::compose(self::proseSections($raw['narrative']), $analytics);

        return [
            'narrative'          => $composed['narrative'],
            'model'              => $model,
            // Only the length warning remains; there are no figure diagnostics,
            // because no figure in the draft comes from the model.
            'warnings'           => $raw['warnings'],
            'dropped_sentences'  => $composed['dropped_sentences'],
            'structured_output'  => $schema,
            'attempts'           => $attempt,
        ];
    }

    /** Retries after a temporary provider failure, and the time they may take in total. */
    public const TRANSIENT_RETRIES = 2;
    public const RETRY_BUDGET_SECONDS = 40;

    /** Replaced in tests so a retry does not really wait. */
    public static ?\Closure $sleeper = null;

    /**
     * Temporary on Google's side: rate limit (429) or a server error
     * (500/502/503/504, e.g. "the model is experiencing high demand"). An
     * invalid request, a rejected key, a missing model or a blocked network is
     * NOT temporary and is never retried.
     */
    public static function isTransient(NarrativeGenerationException $e): bool
    {
        return in_array($e->providerStatus, [429, 500, 502, 503, 504], true);
    }

    /** ~1s, then ~2s - exponential, with +/-50% jitter so clients do not retry in step. */
    public static function backoffMs(int $retry): int
    {
        return (int) round(1000 * (2 ** $retry) * (0.5 + mt_rand() / mt_getrandmax()));
    }

    /**
     * Gemini's sections from its reply: the JSON object asked for, or - from a
     * model that answered in plain text - the whole text as the overview.
     */
    public static function proseSections(string $text): array
    {
        $t = trim($text);
        $t = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $t);
        $decoded = json_decode($t, true);
        if (is_array($decoded)) {
            $out = [];
            foreach (NarrativeComposer::PROSE_FIELDS as $f) {
                $out[$f] = is_string($decoded[$f] ?? null) ? self::clean($decoded[$f]) : '';
            }
            return $out;
        }
        return ['overview' => $text];
    }

    /** Did Google refuse the request because of the response schema / JSON mode? */
    public static function rejectedSchema(NarrativeGenerationException $e): bool
    {
        $detail = strtolower((string) $e->logDetail);
        return in_array($e->errorCode, ['AI_REQUEST_REJECTED', 'AI_REQUEST_FAILED'], true)
            && (str_contains($detail, 'response_schema') || str_contains($detail, 'responseschema')
                || str_contains($detail, 'response_mime_type') || str_contains($detail, 'responsemimetype'));
    }

    /**
     * WHICH MODEL TO CALL.
     *
     * Google retires models, so a name that worked last term can stop
     * existing. GEMINI_MODEL=auto asks the API which models this key can
     * actually use and picks one (cached for an hour), which means a retired
     * default can never take reporting down on its own.
     */
    public function resolveModel(): string
    {
        if (! $this->isAutoModel()) return $this->model();

        $cached = cache()->get('eunify.gemini.auto_model');
        if ($cached) return $cached;

        $models = $this->availableModels();
        if ($models === []) {
            throw new NarrativeGenerationException('AI_MODEL_UNAVAILABLE',
                'EUnify could not ask Google which Gemini models are available for this key.', 502,
                'Set GEMINI_MODEL in backend/.env to a specific model, or run: php artisan eunify:gemini-check');
        }

        foreach (self::AUTO_PREFERENCE as $want) {
            foreach ($models as $name) {
                if (str_contains($name, $want)) {
                    cache()->put('eunify.gemini.auto_model', $name, now()->addHour());
                    return $name;
                }
            }
        }

        cache()->put('eunify.gemini.auto_model', $models[0], now()->addHour());
        return $models[0];
    }

    /**
     * Models this key may call for generateContent, newest-looking first.
     * Returns [] rather than throwing: it is only ever used to help.
     */
    public function availableModels(): array
    {
        if (! $this->isConfigured()) return [];

        try {
            $res = $this->request()->get(self::MODELS, ['pageSize' => 200]);
            if (! $res->successful()) return [];

            $names = [];
            foreach ($res->json('models') ?? [] as $m) {
                $methods = $m['supportedGenerationMethods'] ?? $m['supportedActions'] ?? [];
                if ($methods && ! in_array('generateContent', $methods, true)) continue;
                $name = str_replace('models/', '', $m['name'] ?? '');
                if ($name !== '' && ! str_contains($name, 'embedding')) $names[] = $name;
            }
            rsort($names);
            return $names;
        } catch (\Throwable) {
            return [];
        }
    }

    /** The configured HTTP client: key in a header, never in the URL. */
    protected function request(): \Illuminate\Http\Client\PendingRequest
    {
        $http = Http::withHeaders(['x-goog-api-key' => $this->apiKey])
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout($this->timeout);

        // A LOCAL PHP INSTALL WITH NO CA BUNDLE is the most common reason a
        // development server cannot reach Google at all. Pointing at a bundle
        // fixes it properly; verification is never switched off.
        if ($this->caBundle) $http = $http->withOptions(['verify' => $this->caBundle]);

        return $http;
    }

    /**
     * The one network call. Every failure becomes a NarrativeGenerationException
     * carrying a safe message for the organizer, a hint for whoever runs the
     * server, and the REAL reason for the log.
     */
    protected function send(array $body, ?string $model = null): array
    {
        $model ??= $this->model();

        try {
            $response = $this->request()->post(sprintf(self::ENDPOINT, rawurlencode($model)), $body);
        } catch (ConnectionException $e) {
            throw $this->connectionFailure($e);
        }

        if ($response->successful()) {
            $decoded = $response->json();
            if (! is_array($decoded)) {
                throw $this->fail('AI_MALFORMED_RESPONSE',
                    'The Google Gemini API returned a response EUnify could not read.', 502,
                    'The response was not JSON. Check for a proxy or firewall rewriting responses.',
                    substr((string) $response->body(), 0, 500));
            }
            return $decoded;
        }

        // The provider's own explanation - logged, never shown to a client.
        $status   = $response->status();
        $detail   = self::redact((string) ($response->json('error.message') ?? $response->body()), $this->apiKey);
        $reason   = (string) ($response->json('error.status') ?? '');

        if ($status === 404 || str_contains(strtoupper($reason), 'NOT_FOUND')) {
            $available = $this->availableModels();
            $hint = $available
                ? 'Set GEMINI_MODEL in backend/.env to one of: ' . implode(', ', array_slice($available, 0, 5))
                  . ' (or GEMINI_MODEL=auto), then run: php artisan config:clear'
                : 'Run: php artisan eunify:gemini-check to list the models this key can use.';
            throw $this->fail('AI_MODEL_UNAVAILABLE',
                'The configured Gemini model (' . $model . ') is not available to this server\'s API key.',
                502, $hint, $detail, $status);
        }

        throw match (true) {
            $status === 429 => $this->fail('AI_QUOTA_EXCEEDED',
                'The Google Gemini API usage limit has been reached. No draft was created and the report has not changed. '
              . 'Try again later, or write the narrative yourself.',
                429, 'The key has hit its quota or rate limit. Check the Google AI Studio quota page.', $detail, $status),
            in_array($status, [401, 403], true) => $this->fail('AI_NOT_AUTHORIZED',
                'The server\'s Google Gemini API key was rejected.', 502,
                'Check GEMINI_API_KEY in backend/.env (no quotes or trailing spaces), that the key is enabled for the '
              . 'Generative Language API, then run: php artisan config:clear', $detail, $status),
            $status === 400 => $this->fail('AI_REQUEST_REJECTED',
                'The Google Gemini API rejected EUnify\'s request.', 502,
                'Usually an invalid API key or a malformed model name. Run: php artisan eunify:gemini-check', $detail, $status),
            $status >= 500 => $this->fail('AI_UNAVAILABLE',
                'The Google Gemini API is temporarily unavailable (for example, high demand). No draft was created and '
              . 'the report has not changed. Try again in a few minutes, or write the narrative yourself.',
                503, 'Google returned a server error; this is on their side. Retry shortly.', $detail, $status),
            default => $this->fail('AI_REQUEST_FAILED',
                'The Google Gemini API could not process the request.', 502,
                'Unexpected HTTP ' . $status . ' from Google. See the log entry for the provider message.', $detail, $status),
        };
    }

    /**
     * WHY THE CONNECTION NEVER HAPPENED - named, not swallowed.
     *
     * This used to log the single word "connection" and return one generic
     * message, which made a missing CA bundle, a blocked network and a DNS
     * failure look identical to whoever had to fix it. The cURL text is kept
     * in the log (with the key redacted) and turned into a specific next step.
     */
    protected function connectionFailure(ConnectionException $e): NarrativeGenerationException
    {
        $raw = self::redact($e->getMessage(), $this->apiKey);
        [$code, $message, $status, $hint] = self::classifyConnectionError($raw);

        return $this->fail($code, $message, $status, $hint, $raw);
    }

    /**
     * PURE: turn a cURL/connection message into a named cause and a next step.
     *
     * Separated so the classification can be checked without a network, a
     * framework or a key.
     *
     * @return array{0:string,1:string,2:int,3:string}  code, message, status, hint
     */
    public static function classifyConnectionError(string $raw): array
    {
        $m = strtolower($raw);

        $tls = str_contains($m, 'ssl certificate problem') || str_contains($m, 'unable to get local issuer')
            || str_contains($m, 'certificate verify failed') || str_contains($m, 'self-signed certificate')
            || str_contains($m, 'schannel') || str_contains($m, 'ca certificate') || str_contains($m, 'cacert');

        if ($tls) {
            return ['AI_TLS_ERROR',
                'EUnify could not establish a secure connection to the Google Gemini API from this server.', 503,
                'This server\'s PHP cannot verify Google\'s certificate - usually a missing CA bundle on a local '
              . 'XAMPP/Laragon install. Download https://curl.se/ca/cacert.pem, then either set curl.cainfo and '
              . 'openssl.cafile to its path in php.ini and restart PHP, or set GEMINI_CA_BUNDLE to its path in '
              . 'backend/.env. Never disable certificate verification.'];
        }
        if (str_contains($m, 'could not resolve host') || str_contains($m, 'name or service not known')
            || str_contains($m, 'getaddrinfo')) {
            return ['AI_DNS_ERROR',
                'EUnify could not resolve the Google Gemini API address from this server.', 503,
                'DNS lookup for generativelanguage.googleapis.com failed. Check the server\'s DNS and internet access.'];
        }
        if (str_contains($m, 'timed out') || str_contains($m, 'timeout')) {
            return ['AI_TIMEOUT',
                'The Google Gemini API did not respond in time. Try again, or write the narrative yourself.', 504,
                'Raise GEMINI_TIMEOUT in backend/.env, or check whether a proxy is holding the connection open.'];
        }
        if (str_contains($m, 'refused') || str_contains($m, 'tunnel') || str_contains($m, 'proxy')
            || str_contains($m, 'network is unreachable')) {
            return ['AI_NETWORK_BLOCKED',
                'This server could not reach the Google Gemini API - the connection was refused or blocked.', 503,
                'A firewall, proxy or offline network is blocking outbound HTTPS to '
              . 'generativelanguage.googleapis.com. Test from the server with: '
              . 'curl -I https://generativelanguage.googleapis.com'];
        }

        return ['AI_UNAVAILABLE',
            'The Google Gemini API could not be reached from this server. Try again later, or write the narrative yourself.',
            503, 'Run: php artisan eunify:gemini-check - it prints the exact connection error and what to do about it.'];
    }

    /** Build the exception AND write the real reason to the log, once. */
    protected function fail(string $code, string $message, int $status, ?string $hint = null, ?string $detail = null,
                            ?int $providerStatus = null): NarrativeGenerationException
    {
        Log::error('Gemini request failed', array_filter([
            'code'   => $code,
            'provider_status' => $providerStatus,
            'model'  => $this->model(),
            'reason' => $detail,          // already redacted
            'hint'   => $hint,
        ]));

        return new NarrativeGenerationException($code, $message, $status, $hint, $detail, $providerStatus);
    }

    /**
     * A SELF-CHECK FOR WHOEVER RUNS THE SERVER.
     *
     * Reports what is configured (never the key itself) and what happened on a
     * real call, so "generate failed" becomes a specific, fixable fact.
     */
    public function diagnose(): array
    {
        $key = (string) $this->apiKey;
        $out = [
            'key_configured'   => $this->isConfigured(),
            'key_length'       => $key === '' ? 0 : strlen($key),
            'key_looks_like_google' => str_starts_with($key, 'AIza'),
            'key_last4'        => $key === '' ? null : substr($key, -4),
            'model'            => $this->model(),
            'thinking_level'   => $this->thinkingLevel ?? 'not sent',
            'max_output_tokens'=> $this->maxTokens,
            'sampling'         => 'model defaults (no temperature/topP/topK sent)',
            'timeout_seconds'  => $this->timeout,
            'ca_bundle'        => $this->caBundle ?: null,
            'endpoint_host'    => 'generativelanguage.googleapis.com',
            'config_cached'    => file_exists(base_path('bootstrap/cache/config.php')),
            'reachable'        => false,
            'models_available' => [],
            'error'            => null,
            'hint'             => null,
        ];

        if (! $this->isConfigured()) {
            $out['error'] = 'GEMINI_API_KEY is not set in backend/.env.';
            $out['hint']  = $out['config_cached']
                ? 'The configuration is cached. After editing .env run: php artisan config:clear'
                : 'Add GEMINI_API_KEY=your-key to backend/.env.';
            return $out;
        }

        try {
            $res = $this->request()->get(self::MODELS, ['pageSize' => 200]);
            if ($res->successful()) {
                $out['reachable'] = true;
                $out['models_available'] = array_slice($this->availableModels(), 0, 10);
                $model = $this->isAutoModel() ? ($out['models_available'][0] ?? null) : $this->model();
                $out['model_supported'] = $model !== null
                    && ($this->isAutoModel() || in_array($model, $this->availableModels(), true));
                if ($out['model_supported'] === false) {
                    $out['error'] = 'The configured model is not in the list this key can use.';
                    $out['hint']  = 'Set GEMINI_MODEL to one of models_available, or GEMINI_MODEL=auto.';
                }
            } else {
                $out['error'] = 'HTTP ' . $res->status() . ' from Google: '
                    . self::redact((string) ($res->json('error.message') ?? ''), $this->apiKey);
                $out['hint']  = in_array($res->status(), [401, 403], true)
                    ? 'The key was rejected. Check it in Google AI Studio and that the Generative Language API is enabled.'
                    : 'See the message above.';
            }
        } catch (ConnectionException $e) {
            $x = $this->connectionFailure($e);
            $out['error'] = self::redact($e->getMessage(), $this->apiKey);
            $out['hint']  = $x->hint;
            $out['error_code'] = $x->errorCode;
        } catch (\Throwable $e) {
            $out['error'] = self::redact($e->getMessage(), $this->apiKey);
        }

        return $out;
    }

    /** Remove the key from any text before it is logged or displayed. */
    public static function redact(string $text, ?string $key): string
    {
        if ($key) $text = str_replace($key, '[REDACTED]', $text);
        return preg_replace('/AIza[0-9A-Za-z_\-]{10,}/', '[REDACTED]', $text) ?? $text;
    }

    // ------------------------------------------------------------------ pure

    /**
     * THE ONLY DATA GEMINI RECEIVES.
     *
     * A trimmed copy of the snapshot: the event's descriptive fields and its
     * figures, with not-applicable metrics and their reasons kept as they are.
     * Internal ids, the organizer's name and any participant identity are left
     * out - none of them is needed to summarise the figures.
     */
    public static function facts(array $a): array
    {
        $event = $a['event'] ?? [];
        $sched = $event['schedule'] ?? [];
        $reg   = $a['registration'] ?? ['applicable' => false];
        $att   = $a['attendance'] ?? ['applicable' => false];
        $nn    = fn (array $x) => array_filter($x, fn ($v) => $v !== null);

        $status = fn (array $row) => ['Present' => (int) ($row['Present'] ?? 0), 'Late' => (int) ($row['Late'] ?? 0),
                                      'Absent' => (int) ($row['Absent'] ?? 0), 'Excused' => (int) ($row['Excused'] ?? 0)];

        if ($att['applicable'] ?? false) {
            $rate = $att['attendance_rate'] ?? null;
            $attendance = $nn([
                'applicable'                    => true,
                'session_count'                 => $att['session_count'] ?? null,
                'distinct_attendees'            => $att['attended'] ?? null,
                'distinct_attendees_basis'      => $att['attended_basis'] ?? null,
                'distinct_registered_attendees' => $att['registered_attended'] ?? null,
                'attended_without_registration' => $att['attended_without_registration'] ?? null,
                'registered_without_attendance' => $att['registered_without_record'] ?? null,
                'attended_every_session'        => ($att['session_count'] ?? 0) > 1 ? ($att['attended_every_session'] ?? null) : null,
                'attendance_rate'               => $rate,
                'attendance_rate_denominator'   => $rate !== null ? ($reg['registered'] ?? null) : null,
                'attendance_rate_basis'         => $att['attendance_rate_basis'] ?? null,
                'attendance_rate_reason'        => $att['attendance_rate_reason'] ?? null,
                'total_attendance_records'      => $att['record_count'] ?? null,
                'records_by_status'             => $att['records_by_status'] ?? null,
            ]);
            $daily = array_map(fn ($d) => [
                // null for a date outside the recorded event dates: not a scheduled day.
                'day'                      => $d['day'],
                'date'                     => $d['date'],
                'within_recorded_event_dates' => ! ($d['outside_event_dates'] ?? false),
                'date_label'               => $d['date_label'],
                'sessions'                 => $d['sessions'],
                'total_attendance_records' => $d['record_count'],
                'records_by_status'        => $d['records_by_status'],
                'distinct_attendees'       => $d['attended'],
            ], $att['daily'] ?? []);
            $sessions = array_map(fn ($row) => $nn([
                'session_id'               => $row['session_id'] ?? null,
                'name'                     => $row['session_name'] ?? null,
                'day'                      => $row['day'] ?? null,
                'date'                     => $row['date'] ?? null,
                'start_time'               => $row['start_time'] ?? null,
                'end_time'                 => $row['end_time'] ?? null,
                'within_recorded_event_dates' => isset($row['outside_event_dates']) ? ! $row['outside_event_dates'] : null,
                'total_attendance_records' => (int) ($row['total'] ?? 0),
                'records_by_status'        => $status($row),
                'distinct_attendees'       => (int) ($row['attended'] ?? 0),
            ]), $att['sessions'] ?? []);
        } else {
            $attendance = $nn(['applicable' => false, 'reason' => $att['reason'] ?? null]);
            $daily = [];
            $sessions = [];
        }

        $survey = $a['survey'] ?? ['applicable' => false];
        if ($survey['applicable'] ?? false) {
            $rating = $survey['overall_rating'] ?? null;
            $survey = $nn([
                'applicable'          => true,
                'survey_count'        => $survey['survey_count'] ?? null,
                'submitted_responses' => $survey['response_count'] ?? 0,
                'note'                => $survey['note'] ?? null,
                // The average of every rating answer; its count is ANSWERS, not respondents.
                'overall_rating'      => $rating ? $nn([
                    'average' => $rating['average'] ?? null, 'scale' => $rating['scale'] ?? null,
                    'label' => $rating['label'] ?? null, 'rating_answer_count' => $rating['response_count'] ?? null,
                    'normalised_to_5' => ($rating['normalised'] ?? false) ?: null,
                ]) : null,
                // Each survey run and each question keeps its identity, so a figure
                // stays attached to its own survey and question.
                'surveys'             => array_map(fn ($r) => ['survey_id' => $r['survey_id'] ?? null, 'title' => $r['title'] ?? null,
                                                               'submitted_responses' => $r['response_count'] ?? 0], $survey['surveys'] ?? []),
                'questions'           => $survey['questions'] ?? [],
            ]);
        } else {
            $survey = $nn(['applicable' => false, 'reason' => $survey['reason'] ?? null]);
        }

        return [
            'event_summary' => $nn([
                'title'                 => $event['title'] ?? null,
                'category'              => $event['category'] ?? null,
                'mode'                  => $event['event_mode'] ?? null,
                'venue'                 => $event['venue'] ?? null,
                'held_online_via_meeting_link' => $event['has_meeting_link'] ?? null,
                // What the event record says ...
                'recorded_event_dates'  => $event['date_label'] ?? null,
                'recorded_start'        => $event['start_datetime'] ?? null,
                'recorded_end'          => $event['end_datetime'] ?? null,
                'recorded_as_multi_day' => $event['is_multi_day'] ?? null,
                // ... and the dates attendance sessions were actually held.
                'session_dates'         => $sched['session_dates'] ?? null,
                'session_date_label'    => $sched['session_date_label'] ?? null,
                'session_day_count'     => $sched['session_days'] ?? null,
                'recorded_event_day_count' => isset($event['start_datetime'], $event['end_datetime'])
                    ? (int) round((strtotime(substr($event['end_datetime'], 0, 10)) - strtotime(substr($event['start_datetime'], 0, 10))) / 86400) + 1 : null,
                'scheduled_session_day_count' => ($att['applicable'] ?? false)
                    ? count(array_filter($att['daily'] ?? [], fn ($d) => ($d['day'] ?? null) !== null)) : null,
                'sessions_outside_recorded_event_dates' => ($sched['outside_event_dates'] ?? false) ?: null,
                'registration'          => $reg,
                'attendance'            => $attendance,
            ]),
            'daily_attendance' => $daily,
            'sessions'         => $sessions,
            'survey_summary'   => $survey,
        ];
    }

    /** The generateContent request body. */
    /** The shape Gemini answers in: prose sections only, no figures. */
    public const PROSE_SCHEMA = [
        'type' => 'OBJECT',
        'properties' => [
            'overview'              => ['type' => 'STRING'],
            'attendance_commentary' => ['type' => 'STRING'],
            'survey_commentary'     => ['type' => 'STRING'],
            'closing'               => ['type' => 'STRING'],
        ],
        'required' => ['overview', 'closing'],
    ];

    public static function requestBody(array $facts, ?string $thinkingLevel = null, ?int $maxTokens = null, bool $schema = true): array
    {
        return [
            'systemInstruction' => ['parts' => [['text' => self::SYSTEM_INSTRUCTION]]],
            'contents' => [[
                'role'  => 'user',
                'parts' => [['text' => "FACTS (JSON):\n"
                    . json_encode($facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    . "\n\nWrite the narrative sections now, as a JSON object, following every rule."]],
            ]],
            'generationConfig' => array_filter([
                // NO temperature, topP or topK. Gemini 3.x is tuned for its own
                // defaults, and forcing sampling values is not what keeps a
                // summary factual - the instruction, the supplied facts, the
                // numeric check and the organizer's review are.
                //
                // A CEILING, NOT A TARGET. 1200 tokens cut drafts off
                // mid-sentence; 8000 is headroom so a complete four-to-five
                // paragraph narrative is never truncated by EUnify's own limit.
                // The instruction, not this number, decides the length.
                'maxOutputTokens' => $maxTokens ?? 8000,
                // THINKING: omitted by default, so the model uses its own
                // default. When GEMINI_THINKING_LEVEL is set it goes where the
                // GenerateContent REST schema puts it -
                // generationConfig.thinkingConfig.thinkingLevel - never as a
                // bare generationConfig.thinkingLevel, which is not a field.
                'thinkingConfig'  => $thinkingLevel !== null ? ['thinkingLevel' => $thinkingLevel] : null,
                // JSON sections where the model accepts a response schema.
                'responseMimeType' => $schema ? 'application/json' : null,
                'responseSchema'   => $schema ? self::PROSE_SCHEMA : null,
            ], fn ($v) => $v !== null),
        ];
    }

    /**
     * Pull the draft out of a generateContent response, or say why there is none.
     *
     * @return array{narrative: string, warnings: string[]}
     */
    public static function parseResponse(array $json): array
    {
        if ($reason = $json['promptFeedback']['blockReason'] ?? null) {
            throw new NarrativeGenerationException('AI_BLOCKED',
                'The Google Gemini API declined to draft this narrative (' . $reason . '). Write the narrative yourself.', 422);
        }

        $candidate = $json['candidates'][0] ?? null;
        if (! is_array($candidate)) {
            throw new NarrativeGenerationException('AI_MALFORMED_RESPONSE',
                'The Google Gemini API returned no draft.', 502);
        }

        $finish = $candidate['finishReason'] ?? null;
        if (in_array($finish, ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII'], true)) {
            throw new NarrativeGenerationException('AI_BLOCKED',
                'The Google Gemini API stopped the draft (' . $finish . '). Write the narrative yourself.', 422);
        }

        $text = '';
        foreach ($candidate['content']['parts'] ?? [] as $part) {
            // Thought summaries, where a model returns them, are not the draft.
            if (! empty($part['thought'])) continue;
            if (isset($part['text']) && is_string($part['text'])) $text .= $part['text'];
        }

        $text = self::clean($text);
        if ($text === '') {
            throw new NarrativeGenerationException('AI_MALFORMED_RESPONSE',
                'The Google Gemini API returned an empty draft.', 502);
        }

        $warnings = [];
        if ($finish === 'MAX_TOKENS') {
            $warnings[] = 'The draft reached the length limit and may end mid-sentence. Review the ending.';
        }

        return ['narrative' => $text, 'warnings' => $warnings];
    }

    /** Plain paragraphs: markdown markers removed, whitespace tidied. */
    public static function clean(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        $text = preg_replace('/^\s{0,3}#{1,6}\s*/m', '', $text);     // headings
        $text = preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);        // bold
        $text = preg_replace('/(?<!\*)\*(?!\s)(.+?)(?<!\s)\*(?!\*)/s', '$1', $text); // italics
        $text = preg_replace('/^\s*[-*•]\s+/m', '', $text);            // bullets
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

    /**
     * Numbers in the draft that EUnify's facts do not contain.
     *
     * A WARNING, NOT A FILTER. The organizer is shown the list and decides; the
     * text is never silently altered. Allowed: every number anywhere in the
     * facts, each figure rounded to a whole or one decimal, and the day, year,
     * hour and minute parts of the event's own dates and times.
     */
    public static function ungroundedNumbers(string $narrative, array $facts): array
    {
        $allowed = [];
        $collect = function ($v) use (&$collect, &$allowed) {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    // Identities (session_id, survey_id, question_id) are not figures a narrative may state.
                    if (is_string($k) && str_ends_with($k, '_id')) continue;
                    if (is_int($k)) $allowed[] = (float) $k;
                    $collect($x);
                }
                return;
            }
            if (is_int($v) || is_float($v)) {
                $allowed[] = (float) $v;
                $allowed[] = round((float) $v);
                $allowed[] = round((float) $v, 1);
                return;
            }
            if (is_string($v)) {
                // ISO dates and times, and labels like "Sep 15-17, 2026".
                if (preg_match_all('/\d+(?:\.\d+)?/', $v, $m)) {
                    foreach ($m[0] as $n) {
                        $allowed[] = (float) $n;
                        // 13:00 may be written 1 p.m.
                        if ((float) $n > 12 && (float) $n < 24) $allowed[] = (float) $n - 12;
                    }
                }
            }
        };
        $collect($facts);

        preg_match_all('/(?<![\w.])\d{1,3}(?:,\d{3})+(?:\.\d+)?|(?<![\w.])\d+(?:\.\d+)?/', $narrative, $m);

        $bad = [];
        foreach ($m[0] as $raw) {
            $n = (float) str_replace(',', '', $raw);
            $ok = false;
            foreach ($allowed as $a) {
                if (abs($a - $n) < 0.051) { $ok = true; break; }
            }
            if (! $ok) $bad[] = $raw;
        }

        return array_values(array_unique($bad));
    }
}
