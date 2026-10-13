<?php
namespace App\Services;

use App\Models\AcceptedEmailDomain;

/**
 * The single authority on which email domains may register.
 *
 * ONE SOURCE, not a constant repeated per controller. Manual account creation
 * and CSV import both ask this class, so the two can never drift apart and an
 * administrator changing the list changes every flow at once.
 *
 * AN EMPTY LIST MEANS NO RESTRICTION. That is deliberate: EUnify should be
 * deployable at an institution that does not want a domain rule, and a system
 * that cannot express "no restriction" forces someone to invent a fake domain.
 */
class EmailDomainService
{
    /** Active domains, lowercased, without the leading '@'. */
    public function accepted(): array
    {
        return AcceptedEmailDomain::where('is_active', true)
            ->pluck('domain')
            ->map(fn ($d) => ltrim(strtolower(trim($d)), '@'))
            ->filter()
            ->values()
            ->all();
    }

    public function isAllowed(string $email): bool
    {
        $domains = $this->accepted();
        if ($domains === []) return true;          // unrestricted by configuration

        $at = strrpos($email, '@');
        if ($at === false) return false;

        $emailDomain = strtolower(substr($email, $at + 1));

        return in_array($emailDomain, $domains, true);
    }

    /** Message shown when an address is refused, naming what IS accepted. */
    public function rejectionMessage(): string
    {
        $domains = $this->accepted();
        if ($domains === []) return 'That email address is not accepted.';

        $list = implode(', ', array_map(fn ($d) => '@' . $d, $domains));

        return count($domains) === 1
            ? "Email must belong to the {$list} domain."
            : "Email must belong to one of these domains: {$list}.";
    }

    /** Normalises '@Example.EDU ' to 'example.edu' before storage. */
    public function normalise(string $domain): string
    {
        return ltrim(strtolower(trim($domain)), '@');
    }
}
