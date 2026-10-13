<?php
namespace App\Services\Reporting;

use RuntimeException;

/**
 * Why the Google Gemini API could not produce a draft, in terms the organizer
 * can act on. The message never contains the API key or the raw provider body.
 */
class NarrativeGenerationException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 502,
        /** A curated next step for whoever runs this server. Never raw provider output. */
        public readonly ?string $hint = null,
        /** The real underlying reason, for the LOG only - never returned to a client. */
        public readonly ?string $logDetail = null,
        /** Google's HTTP status when Google answered; null when no answer was received. */
        public readonly ?int $providerStatus = null,
    ) {
        parent::__construct($message);
    }
}
