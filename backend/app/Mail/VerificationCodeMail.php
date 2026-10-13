<?php
namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Content, Envelope};
use Illuminate\Queue\SerializesModels;

/**
 * THE ONE EMAIL THAT CARRIES A ONE-TIME CODE.
 *
 * Every code EUnify issues - account activation, password reset, guest email
 * verification - is the same kind of message: here is your code, here is how
 * long it lasts, here is what to do with it. So there is ONE mailable with a
 * purpose, not three near-identical classes: one code path to audit, one
 * template to keep correct.
 *
 * The code lives only in the rendered message. It is not logged, not returned
 * to any client, and not placed in the subject line - subjects appear in
 * notification previews on a locked phone screen.
 *
 * NOT QUEUED. Queueable is available but deliberately not implemented: the
 * project runs QUEUE_CONNECTION=sync, and a queued code email would report
 * success to the caller before anything had been sent. The caller needs to know
 * whether delivery actually happened, so it is sent inline and a failure is a
 * failure.
 */
class VerificationCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public const ACTIVATION      = 'activation';
    public const PASSWORD_RESET  = 'password_reset';
    public const GUEST_ACCESS    = 'guest_access';
    public const EVENT_ACCESS    = 'event_access';

    /**
     * @param  string      $purpose    one of the constants above
     * @param  string      $code       the one-time code, for the recipient only
     * @param  string|null $name       how to address the recipient
     * @param  string|null $expiresIn  human wording for the validity window
     * @param  string|null $context    e.g. the event title, for event access
     */
    public function __construct(
        public readonly string $purpose,
        public readonly string $code,
        public readonly ?string $name = null,
        public readonly ?string $expiresIn = null,
        public readonly ?string $context = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->purpose) {
            self::ACTIVATION     => 'Activate your EUnify account',
            self::PASSWORD_RESET => 'Reset your EUnify password',
            self::GUEST_ACCESS   => 'Your EUnify verification code',
            self::EVENT_ACCESS   => 'Your EUnify event access code',
            default              => 'Your EUnify verification code',
        });
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.verification-code',
            text: 'emails.verification-code-text',
            with: [
                'heading'      => $this->heading(),
                'instruction'  => $this->instruction(),
                'code'         => $this->code,
                'name'         => $this->name,
                'expiresIn'    => $this->expiresIn,
                'context'      => $this->context,
            ],
        );
    }

    private function heading(): string
    {
        return match ($this->purpose) {
            self::ACTIVATION     => 'Activate your account',
            self::PASSWORD_RESET => 'Reset your password',
            self::EVENT_ACCESS   => 'Your event access code',
            default              => 'Verify your email address',
        };
    }

    private function instruction(): string
    {
        return match ($this->purpose) {
            self::ACTIVATION => 'An EUnify account has been created for you at Manuel S. Enverga '
                .'University Foundation. Enter this activation code on the activation screen, then '
                .'choose your own password.',
            self::PASSWORD_RESET => 'A password reset was requested for your EUnify account. Enter '
                .'this code on the reset screen to choose a new password. If you did not request '
                .'this, you can ignore this email - your password has not been changed.',
            self::EVENT_ACCESS => 'Use this code to access the event below in EUnify.',
            default => 'Enter this code in EUnify to confirm that this email address is yours.',
        };
    }
}
