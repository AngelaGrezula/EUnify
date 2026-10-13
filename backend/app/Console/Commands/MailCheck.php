<?php
namespace App\Console\Commands;

use App\Mail\VerificationCodeMail;
use App\Services\Mail\CodeDeliveryService;
use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\{DB, Mail};
use Throwable;

/**
 * `php artisan eunify:mail-check [address]`
 *
 * Answers the one question you cannot answer from code: does SMTP actually
 * work from THIS machine, with THESE credentials?
 *
 * Without an address it only reports the configuration. With an address it
 * sends a real email through the real transport, so a success here means a
 * message genuinely left the server - which the test suite, running against a
 * fake mailer, can never tell you.
 *
 * The sample it sends uses an OBVIOUSLY FAKE code. It is a live send to an
 * address someone typed on a command line, so it must not be a usable
 * credential for anything.
 */
class MailCheck extends Command
{
    protected $signature   = 'eunify:mail-check {address? : send a real test email here}';
    protected $description = 'Check the mail configuration, and optionally send a real test email';

    public function handle(): int
    {
        $this->line('');
        $this->info('EUnify mail check');
        $this->line('');

        $mailer  = (string) config('mail.default');
        $safe    = CodeDeliveryService::transportIsSafe();
        $deliver = CodeDeliveryService::canDeliver();

        $this->line('CONFIGURATION');
        $this->line('  config/mail.php ........ '.(is_file(config_path('mail.php')) ? 'present' : 'MISSING'));
        $this->line('  MAIL_MAILER ............ '.($mailer ?: 'NOT SET').match ($mailer) {
            'log'   => '   <-- writes codes to storage/logs; refused',
            // `array` keeps mail in memory. The test suite needs it; a server
            // using it would accept activations nobody can ever complete.
            'array' => '   <-- delivers NOTHING; for automated tests only',
            default => '',
        });
        $this->line('  config cached .......... '.(app()->configurationIsCached()
            ? 'YES (run php artisan config:clear after editing .env)' : 'no'));
        $this->line('');

        if ($mailer === 'smtp') {
            $this->line('SMTP');
            $this->line('  host:port .............. '.(config('mail.mailers.smtp.host') ?: 'NOT SET')
                .':'.(config('mail.mailers.smtp.port') ?: 'NOT SET'));
            $this->line('  scheme ................. '.(config('mail.mailers.smtp.scheme') ?: '(provider default)'));
            $this->line('  username ............... '.(config('mail.mailers.smtp.username') ?: 'NOT SET'));
            // Never print the password. Its LENGTH is enough to tell a pasted
            // value from an empty one, and a Gmail App Password is 16 chars.
            $pass = (string) config('mail.mailers.smtp.password');
            $this->line('  password ............... '.($pass === ''
                ? 'NOT SET'
                : 'set ('.strlen($pass).' chars, never printed)'));
            $this->line('');
        }

        $this->line('FROM');
        $this->line('  address ................ '.(config('mail.from.address') ?: 'NOT SET'));
        $this->line('  name ................... '.(config('mail.from.name') ?: 'NOT SET'));
        $this->line('');

        $this->line('ACCOUNTS WITHOUT AN EMAIL ADDRESS');
        $this->reportAddressGaps();

        if (! $deliver) {
            $this->error($safe && $mailer === 'array'
                ? 'MAIL_MAILER=array keeps every email in memory. NOTHING IS DELIVERED.'
                : 'Mail cannot be used for one-time codes in this state.');
            $this->line('');
            $this->line('Next step:');
            $this->line('  '.CodeDeliveryService::configurationHint());
            $this->line('');
            return self::FAILURE;
        }

        if (! $address = $this->argument('address')) {
            $this->info('Configuration looks usable. This has NOT sent anything.');
            $this->line('  Prove delivery with:  php artisan eunify:mail-check you@example.com');
            $this->line('  Then check that inbox AND its spam folder.');
            $this->line('');
            return self::SUCCESS;
        }

        $this->line("SENDING a test email to {$address} ...");

        try {
            // A deliberately fake code: this is a live send to an address from
            // the command line and must not be usable for anything.
            Mail::to($address)->send(new VerificationCodeMail(
                VerificationCodeMail::GUEST_ACCESS, 'TESTME', 'EUnify administrator', '10 minutes'
            ));

            $this->info('Accepted by the mail transport.');
            $this->line('');
            $this->line('  That means the server handed the message over successfully. It does NOT');
            $this->line('  prove it reached the inbox - check the inbox and the spam folder. The');
            $this->line('  code in that email is the literal word TESTME and activates nothing.');
            $this->line('');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('The send failed: '.$e->getMessage());
            $this->line('');
            $this->line('Common causes, in the order worth checking:');
            $this->line('  "Username and Password not accepted"  Gmail needs an APP PASSWORD, not');
            $this->line('                                        the account password.');
            $this->line('  "Connection could not be established" wrong MAIL_HOST/MAIL_PORT, or the');
            $this->line('                                        network blocks outbound 587/465.');
            $this->line('  "certificate verify failed"           PHP has no CA bundle; set curl.cainfo');
            $this->line('                                        and openssl.cafile in php.ini.');
            $this->line('  stale settings                        run php artisan config:clear and');
            $this->line('                                        restart php artisan serve.');
            $this->line('');
            return self::FAILURE;
        }
    }

    /**
     * WHICH EXISTING ROWS COULD NOT BE EMAILED A CODE TODAY.
     *
     * Read-only, and deliberately so. Every account-creation path now requires
     * a valid email address, but rows created before that may have none, and
     * the spec for this work is explicit: report them, change nothing.
     *
     * users.email and guest_participants.email are both NOT NULL in the
     * schema, so only event_external_participants can be blank - its column is
     * VARCHAR(255) NULL and stays that way, because tightening it would
     * invalidate rows an organizer added before email was required.
     */
    private function reportAddressGaps(): void
    {
        $users = User::where(fn ($q) => $q->whereNull('email')->orWhere('email', ''))->count();
        $this->line('  users .................. '.($users === 0 ? 'none' : $users.' - see below'));

        $guests = DB::table('guest_participants')
            ->where(fn ($q) => $q->whereNull('email')->orWhere('email', ''))->count();
        $this->line('  guest_participants ..... '.($guests === 0 ? 'none' : $guests.' - see below'));

        $external = DB::table('event_external_participants')
            ->where(fn ($q) => $q->whereNull('email')->orWhere('email', ''))->count();
        $this->line('  external participants .. '.($external === 0 ? 'none' : $external.' - see below'));

        if ($users + $guests + $external === 0) {
            $this->line('  Every account can be sent a code.');
            $this->line('');
            return;
        }

        $this->line('');
        $this->warn('  Some rows predate the email requirement and cannot be emailed a code.');
        $this->line('  NOTHING HAS BEEN CHANGED. Recommended, in this order:');
        $this->line('    1. Leave the rows in place. They keep their history, and any access code');
        $this->line('       already issued to them still works.');
        $this->line('    2. For an external participant with no address, record attendance through');
        $this->line('       Manual entry on the Attendance tab - it is attributed and asks why.');
        $this->line('    3. Only if a row genuinely needs a code: add the address with the normal');
        $this->line('       edit screen, then re-issue. Do not back-fill addresses in SQL.');
        $this->line('    4. Do NOT make the column NOT NULL. That would invalidate these rows;');
        $this->line('       the requirement is enforced where new rows are created instead.');
        $this->line('');
    }
}
