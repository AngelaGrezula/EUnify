<?php
namespace App\Services\Mail;

use App\Mail\VerificationCodeMail;
use Illuminate\Support\Facades\{Log, Mail};
use Throwable;

/**
 * THE ONLY WAY A ONE-TIME CODE LEAVES THIS APPLICATION.
 *
 * Every flow that issues a code - activation, password reset, guest email
 * verification, event access - hands it to this class and never anywhere else.
 * That is the point: with one exit there is one place to be sure the code is
 * not logged, not echoed to a client and not written to disk.
 *
 * WHAT IT REPLACED. There was no mail layer at all, so the codes were returned
 * in API responses: `activation_code` and `reset_code` to the administrator,
 * and `dev_reset_code` / `dev_verification_code` to anyone running locally.
 * Every one of those is gone.
 *
 * THREE RULES, and they are the whole class:
 *
 *   1. THE CODE IS NEVER LOGGED. A failure is logged with the recipient, the
 *      purpose and the transport's own message - never the code. The caller
 *      gets a boolean; it has no way to put the code in a response either.
 *
 *   2. A FAILURE IS A FAILURE. send() returns false rather than throwing, so a
 *      caller decides what a failed delivery means for its own flow - but no
 *      caller may report success on a false. Nothing here retries silently and
 *      nothing falls back to a transport that writes to disk.
 *
 *   3. THE `log` TRANSPORT IS REFUSED. It renders the whole email, code
 *      included, into storage/logs/laravel.log. config/mail.php already keeps
 *      it out of the default and out of the failover chain; this makes an .env
 *      edit unable to undo that.
 */
class CodeDeliveryService
{
    /**
     * Send a code to one address.
     *
     * @return bool true only when the mail transport accepted the message
     */
    public function send(string $email, string $purpose, string $code,
        ?string $name = null, ?string $expiresIn = null, ?string $context = null): bool
    {
        if (trim($email) === '') {
            Log::warning('Code email not sent: no address', ['purpose' => $purpose]);
            return false;
        }

        if (! self::canDeliver()) {
            Log::error('Code email not sent: mail transport cannot deliver', [
                'purpose'   => $purpose,
                'mailer'    => config('mail.default'),
                'reason'    => self::transportIsSafe()
                    ? 'the `array` transport keeps mail in memory and delivers nothing'
                    : 'the transport would expose the code or is not set',
                'next_step' => 'Set MAIL_MAILER=smtp and the MAIL_* credentials in backend/.env, '
                             . 'then run: php artisan config:clear',
            ]);
            return false;
        }

        try {
            Mail::to($email)->send(
                new VerificationCodeMail($purpose, $code, $name, $expiresIn, $context)
            );
            // Recorded so an administrator can tell delivery was attempted.
            // The address and the purpose only; there is no code in this line.
            Log::info('Code email sent', ['purpose' => $purpose, 'to' => self::maskEmail($email)]);
            return true;
        } catch (Throwable $e) {
            // getMessage() comes from the transport (connection refused, auth
            // failed, relay denied). It describes the CONNECTION, never the
            // message body, so it cannot carry the code.
            Log::error('Code email failed to send', [
                'purpose' => $purpose,
                'to'      => self::maskEmail($email),
                'reason'  => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * CAN THIS TRANSPORT ACTUALLY PUT AN EMAIL IN SOMEONE'S INBOX?
     *
     * Two different questions, and conflating them was a real hole:
     *
     *   transportIsSafe()  does it keep the code out of OUR files?
     *   canDeliver()       will a real person actually receive it?
     *
     * `array` answers yes to the first and no to the second: it holds messages
     * in memory and delivers nothing. The test suite needs it, so it is
     * accepted there and ONLY there. Outside the testing environment it is
     * treated as "not configured", because a server quietly accepting
     * activations that nobody can complete is worse than one that refuses.
     */
    public static function canDeliver(): bool
    {
        if (! self::transportIsSafe()) {
            return false;
        }

        if ((string) config('mail.default') === 'array') {
            // app()->runningUnitTests() is APP_ENV=testing, which phpunit.xml
            // sets. A developer who puts array in .env gets a refusal.
            return app()->runningUnitTests();
        }

        return true;
    }

    /**
     * Is the configured transport one that keeps the code out of our own files?
     *
     * This is about EXPOSURE only - see canDeliver() for whether it can reach
     * an inbox. `log` is refused for the reason in the class comment.
     */
    public static function transportIsSafe(): bool
    {
        $mailer = (string) config('mail.default');

        if ($mailer === '' || $mailer === 'log') {
            return false;
        }

        // A failover chain that ends in `log` leaks on the first SMTP outage.
        if ($mailer === 'failover') {
            return ! in_array('log', (array) config('mail.mailers.failover.mailers', []), true);
        }

        return true;
    }

    /**
     * What an administrator needs to be told when mail is not usable yet, and
     * nothing more. Safe to show in the interface: it names settings, not
     * secrets, and never a code.
     */
    public static function configurationHint(): string
    {
        if ((string) config('mail.default') === 'array' && ! app()->runningUnitTests()) {
            return 'MAIL_MAILER=array keeps email in memory and delivers nothing. Set '
                 . 'MAIL_MAILER=smtp and the MAIL_* values in backend/.env, then run: '
                 . 'php artisan config:clear';
        }

        return self::transportIsSafe()
            ? 'Check the mail credentials in backend/.env, then run: php artisan config:clear'
            : 'Email is not configured on this server. Set MAIL_MAILER=smtp and the MAIL_* '
              . 'values in backend/.env, then run: php artisan config:clear';
    }

    /** m****a@mseuf.edu.ph - enough to identify the row, not to harvest it. */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $visible = strlen($local) <= 2
            ? substr($local, 0, 1)
            : substr($local, 0, 1).str_repeat('*', max(1, strlen($local) - 2)).substr($local, -1);

        return $domain === '' ? $visible : "{$visible}@{$domain}";
    }
}
