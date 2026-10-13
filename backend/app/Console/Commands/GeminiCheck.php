<?php
namespace App\Console\Commands;

use App\Services\Reporting\{GeminiNarrativeService, NarrativeGenerationException};
use Illuminate\Console\Command;

/**
 * php artisan eunify:gemini-check
 *
 * ONE COMMAND THAT SAYS WHY AI DRAFTING IS NOT WORKING.
 *
 * "The Google Gemini API could not be reached" is what the organizer sees; it
 * is not a diagnosis. This prints what this server is actually configured with,
 * what happened on a real call to Google, which models the key may use, and the
 * next step to take. The key itself is never printed - only whether one is set,
 * its length and last four characters, which is enough to spot a truncated or
 * quoted value without revealing it.
 */
class GeminiCheck extends Command
{
    protected $signature = 'eunify:gemini-check {--draft : also send a tiny real generateContent request}';
    protected $description = 'Diagnose the Google Gemini API configuration and connectivity';

    public function handle(GeminiNarrativeService $gemini): int
    {
        $this->info('EUnify — Google Gemini API check');
        $d = $gemini->diagnose();

        $this->line('');
        $this->line('  Key configured .... ' . ($d['key_configured'] ? 'yes' : 'NO'));
        if ($d['key_configured']) {
            $this->line('  Key looks like .... ' . ($d['key_looks_like_google'] ? 'a Google API key' : 'NOT a Google key (should start with AIza)'));
            $this->line('  Key length/last4 .. ' . $d['key_length'] . ' chars, ending ' . $d['key_last4']);
        }
        $this->line('  Model ............. ' . $d['model']);
        $this->line('  Thinking level .... ' . $d['thinking_level']);
        $this->line('  Max output tokens . ' . $d['max_output_tokens'] . ' (ceiling, not a target)');
        $this->line('  Sampling .......... ' . $d['sampling']);
        $this->line('  Timeout ........... ' . $d['timeout_seconds'] . 's');
        $this->line('  CA bundle ......... ' . ($d['ca_bundle'] ?: 'PHP default'));
        $this->line('  Config cached ..... ' . ($d['config_cached'] ? 'YES - run "php artisan config:clear" after editing .env' : 'no'));
        $this->line('  Reachable ......... ' . ($d['reachable'] ? 'yes' : 'NO'));

        if ($d['models_available']) {
            $this->line('  Models available .. ' . implode(', ', $d['models_available']));
        }

        if ($d['error']) {
            $this->line('');
            $this->error('  Problem: ' . $d['error']);
            if (! empty($d['hint'])) $this->warn('  Next step: ' . $d['hint']);
            return self::FAILURE;
        }

        if ($this->option('draft')) {
            $this->line('');
            $this->line('  Sending a real generateContent request…');
            try {
                $out = $gemini->generate([
                    'event' => ['title' => 'Connectivity Check', 'date_label' => 'today', 'event_mode' => 'On-Ground'],
                    'registration' => ['applicable' => true, 'registered' => 2],
                    'attendance'   => ['applicable' => true, 'attended' => 1, 'session_count' => 1,
                                       'records_by_status' => ['Present' => 1, 'Late' => 0, 'Absent' => 1, 'Excused' => 0],
                                       'attendance_rate' => 50.0],
                    'survey'       => ['applicable' => false, 'reason' => 'Surveys were not enabled for this event.'],
                ]);
                $paras = count(preg_split("/\n\s*\n/", trim($out['narrative'])));
                $this->info('  Success — model ' . $out['model'] . ' returned '
                    . str_word_count($out['narrative']) . ' words in ' . $paras . ' paragraph(s).');
                foreach ($out['warnings'] as $w) $this->warn('  Warning: ' . $w);
                $this->line('  ' . \Illuminate\Support\Str::limit(str_replace("\n", ' ', $out['narrative']), 200));
            } catch (NarrativeGenerationException $e) {
                $this->error('  ' . $e->errorCode . ': ' . $e->getMessage());
                if ($e->hint) $this->warn('  Next step: ' . $e->hint);
                if ($e->logDetail) $this->line('  Provider said: ' . $e->logDetail);
                return self::FAILURE;
            }
        }

        $this->line('');
        $this->info('  Gemini configuration looks good.'
            . ($this->option('draft') ? '' : ' Re-run with --draft to send a real request.'));
        return self::SUCCESS;
    }
}
