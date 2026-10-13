<?php
namespace Database\Seeders\Demo;

/**
 * EVERY DEMO ACCOUNT EITHER PROFILE CAN CREATE, IN ONE PLACE.
 *
 * Both profiles draw their accounts from this roster, so an account means the
 * same thing in both: demo.participant01 is always Ana Estrada, a Faculty
 * member of CCMS with the identification number DEMO-P001. Switching profiles
 * therefore updates an account in place instead of colliding on the unique
 * email or identification-number indexes.
 *
 * How a demo account is recognised (both conditions, never one alone):
 *   - the address is demo.<something>@mseuf.edu.ph, and
 *   - the employee or student number begins with DEMO-.
 *
 * All names are invented. Addresses use mseuf.edu.ph only because
 * accepted_email_domains requires that domain; they are not real mailboxes and
 * no mail is ever sent to them by the seeders.
 */
final class DemoRoster
{
    public const PREFIX = 'DEMO-';
    public const DOMAIN = 'mseuf.edu.ph';

    private const FIRST = ['Ana', 'Benito', 'Carmela', 'Diego', 'Elena', 'Fidel', 'Gloria', 'Hector',
        'Imelda', 'Joel', 'Karina', 'Lito', 'Marites', 'Nestor', 'Olivia', 'Pedro', 'Queenie', 'Rodel',
        'Sheila', 'Tomas', 'Ursula', 'Victor', 'Wilma', 'Xavier', 'Yolanda', 'Zaldy', 'Aurora', 'Bernard',
        'Cristina', 'Danilo', 'Estela', 'Florante', 'Gemma', 'Herminio', 'Isabel', 'Jaime', 'Katherine',
        'Leonardo', 'Mylene', 'Noel'];

    private const LAST = ['Estrada', 'Fajardo', 'Garcia', 'Hernandez', 'Ibanez', 'Jimenez', 'Katigbak',
        'Lazaro', 'Marquez', 'Navarro', 'Ocampo', 'Pascual', 'Quiambao', 'Robles', 'Salazar', 'Tolentino',
        'Umali', 'Valdez', 'Villanueva', 'Yap', 'Zamora', 'Aquino', 'Bernardo', 'Castillo', 'Dimaculangan',
        'Enriquez', 'Flores', 'Gonzales', 'Herrera', 'Ilagan', 'Javier', 'Lacson', 'Manalo', 'Nolasco',
        'Ortega', 'Panganiban', 'Quintos', 'Ramos', 'Santiago', 'Tan'];

    private const TYPES = ['Faculty', 'Faculty', 'Student', 'Student', 'Staff'];
    private const DEPTS = ['CCMS', 'CEA', 'CBA', 'SHS', 'HR', 'ADMIN'];

    /** Number of participant accounts the roster can provide. */
    public const MAX_PARTICIPANTS = 40;

    /**
     * Every account, keyed by slug.
     *
     * @return array<string, array{slug:string, first:string, last:string, type:string,
     *                             roles:string[], dept:string, id_number:string, job_title:?string}>
     */
    public static function all(): array
    {
        $out = [];
        $add = function (string $slug, string $first, string $last, string $type, array $roles,
                         string $dept, string $id, ?string $title) use (&$out) {
            $out[$slug] = ['slug' => $slug, 'first' => $first, 'last' => $last, 'type' => $type,
                           'roles' => $roles, 'dept' => $dept, 'id_number' => $id, 'job_title' => $title];
        };

        $add('demo.admin',      'Dolores', 'Alvarez',  'Staff',   ['Administrator'], 'ADMIN', self::PREFIX.'A001', 'Systems Administrator');
        $add('demo.organizer1', 'Ramon',   'Bautista', 'Faculty', ['Organizer'],     'CCMS',  self::PREFIX.'O001', 'Training Coordinator');
        $add('demo.organizer2', 'Liza',    'Coronel',  'Faculty', ['Organizer'],     'CEA',   self::PREFIX.'O002', 'Associate Professor');
        $add('demo.organizer3', 'Mateo',   'Dizon',    'Staff',   ['Organizer'],     'ADMIN', self::PREFIX.'O003', 'Events Officer');

        for ($i = 1; $i <= self::MAX_PARTICIPANTS; $i++) {
            $type = self::TYPES[($i - 1) % count(self::TYPES)];
            $add(self::participant($i), self::FIRST[$i - 1], self::LAST[$i - 1], $type, ['Participant'],
                 self::DEPTS[($i - 1) % count(self::DEPTS)], self::PREFIX.sprintf('P%03d', $i),
                 $type === 'Faculty' ? 'Instructor' : ($type === 'Staff' ? 'Administrative Staff' : null));
        }
        return $out;
    }

    public static function participant(int $n): string
    {
        return sprintf('demo.participant%02d', $n);
    }

    /** @return string[] demo.participant01 .. demo.participantNN */
    public static function participants(int $count): array
    {
        return array_map([self::class, 'participant'], range(1, $count));
    }

    public static function email(string $slug): string
    {
        return $slug.'@'.self::DOMAIN;
    }

    /** Does this address / identification pair belong to a demo account? */
    public static function isDemoAccount(?string $email, ?string $employeeNumber, ?string $studentNumber): bool
    {
        return (bool) preg_match('/^demo\.[a-z0-9.]+@'.preg_quote(self::DOMAIN, '/').'$/', (string) $email)
            && (str_starts_with((string) $employeeNumber, self::PREFIX)
                || str_starts_with((string) $studentNumber, self::PREFIX));
    }
}
