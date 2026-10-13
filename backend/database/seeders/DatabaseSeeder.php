<?php
namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\{Role, Department, Classification, EventCategory,
                CollaboratorType, Venue, User, SurveyTemplate, SurveyTemplateQuestion};
use Illuminate\Support\Facades\Hash;

/**
 * Seeds reference data plus a small demo dataset.
 *
 * If you imported EUnify_Final_Database.sql you already have all of this -
 * running the seeder again is harmless (it uses firstOrCreate) but unnecessary.
 *
 * ALL activated demo accounts use the password: Password123
 *
 * Passwords are hashed here by Laravel's own hasher, so this seeder is the
 * authoritative way to guarantee the documented credentials work. If a login
 * ever fails on a fresh machine, run:
 *
 *     php artisan db:seed
 *
 * It repairs the demo password hashes in place without touching the schema.
 *
 * Change these before any real deployment.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['Administrator','Manages accounts, roles, and system reference data'],
            ['Organizer','Creates and manages events, attendance, and surveys'],
            ['Participant','Views events, registers, checks in, and answers surveys'],
        ] as [$name,$desc]) {
            Role::firstOrCreate(['role_name'=>$name], ['description'=>$desc]);
        }

        foreach ([
            ['University Administration','ADMIN'],
            ['College of Computing and Multimedia Studies','CCMS'],
            ['College of Engineering and Architecture','CEA'],
            ['College of Business and Accountancy','CBA'],
            ['Senior High School','SHS'],
            ['Human Resources','HR'],
        ] as [$n,$c]) {
            Department::firstOrCreate(['department_name'=>$n], ['department_code'=>$c]);
        }


        foreach (['Faculty','Staff','Student','All Staff','Graduate Student'] as $c) {
            Classification::firstOrCreate(['classification_name'=>$c]);
        }

        foreach (['Seminar','Workshop','Conference','Webinar','Orientation','Training',
                  'Department Gathering','Institutional Celebration','Other'] as $c) {
            EventCategory::firstOrCreate(['category_name'=>$c]);
        }

        foreach (['Facilitator','Moderator','Documentation','Technical Support','Volunteer'] as $t) {
            CollaboratorType::firstOrCreate(['type_name'=>$t]);
        }

        // Venue coordinates are PLACEHOLDERS near MSEUF Lucena.
        // Replace them with real GPS readings taken at each venue before
        // relying on geofence validation.
        foreach ([
            ['Multi-Purpose Hall','Main Building',300,13.93140000,121.61730000,60],
            ['CCMS Audio-Visual Room','CCMS Building',80,13.93180000,121.61780000,40],
            ['University Auditorium','Admin Building',500,13.93100000,121.61700000,75],
            ['Covered Court','Sports Complex',1000,13.93220000,121.61820000,90],
            ['Seminar Room 1','CCMS Building',40,13.93185000,121.61790000,30],
        ] as [$n,$b,$cap,$lat,$lng,$r]) {
            Venue::firstOrCreate(['venue_name'=>$n], [
                'building'=>$b,'capacity'=>$cap,'latitude'=>$lat,
                'longitude'=>$lng,'geofence_radius_meters'=>$r,
            ]);
        }

        $this->seedUsers();
        $this->seedSurveyTemplate();
    }

    private function seedUsers(): void
    {
        $admin = Role::where('role_name','Administrator')->first();
        $org   = Role::where('role_name','Organizer')->first();
        $part  = Role::where('role_name','Participant')->first();
        $ccms  = Department::where('department_code','CCMS')->first();
        $adm   = Department::where('department_code','ADMIN')->first();

        $accounts = [
            ['System','Administrator','admin@mseuf.edu.ph','EMP-2024-891',null,'Staff',$adm,[$admin,$org],true,'IT Administrator'],
            ['Maria','Santos','m.santos@mseuf.edu.ph','EMP-2023-00123',null,'Faculty',$ccms,[$org,$part],false,'Training Officer'],
            ['Juan','Dela Cruz','j.delacruz@mseuf.edu.ph','EMP-2023-00456',null,'Faculty',$ccms,[$org,$part],false,'Associate Professor'],
            ['Ana','Reyes','a.reyes@mseuf.edu.ph',null,'2022-00789','Student',$ccms,[$part],false,null],
            ['Paolo','Mendoza','p.mendoza@mseuf.edu.ph',null,'2022-00790','Student',$ccms,[$part],false,null],
        ];

        foreach ($accounts as [$fn,$ln,$email,$emp,$stu,$type,$dept,$roles,$super,$title]) {
            // The last account is left in Pending Activation on purpose, so you
            // can demonstrate the activation flow end to end.
            $isPending = $email === 'p.mendoza@mseuf.edu.ph';

            // updateOrCreate, NOT firstOrCreate: if the row already exists with a
            // stale or wrong password hash (for example from an older SQL import),
            // this re-derives it through Laravel's own hasher and repairs it in
            // place. Running `php artisan db:seed` is therefore the supported way
            // to restore the documented demo credentials.
            $user = User::updateOrCreate(['email'=>$email], [
                'first_name'=>$fn,'last_name'=>$ln,
                'employee_number'=>$emp,'student_number'=>$stu,
                'password_hash'=>$isPending ? null : Hash::make('Password123'),
                'account_type'=>$type,'department_id'=>$dept?->department_id,
                'account_status'=>$isPending ? 'Pending Activation' : 'Active',
                'is_super_admin'=>$super,'job_title'=>$title,
            ]);

            foreach ($roles as $role) {
                if ($role && ! $user->roles()->where('roles.role_id',$role->role_id)->exists()) {
                    $user->roles()->attach($role->role_id, ['assigned_at'=>now()]);
                }
            }
        }
    }

    /**
     * SYSTEM templates.
     *
     * is_system MUST be true here. The SQL seed already marks these as system
     * templates; if this seeder created them without the flag, the same three
     * templates would be organizer-owned on a Laravel-seeded database and
     * system-owned on a SQL-seeded one - so an organizer could edit the
     * institution's templates on one environment and not the other.
     *
     * firstOrCreate is keyed on (created_by, template_name) to match the
     * owner-scoped unique index; keying on the name alone would find another
     * organizer's identically-named template and silently adopt it.
     */
    private function seedSurveyTemplate(): void
    {
        $categories = config('eunify.survey_categories');
        $order = fn (string $c) => (int) array_search($c, $categories, true) + 1;

        $blueprints = [
            ['Standard Post-Event Evaluation', 'Default institutional evaluation instrument', [
                ["Rate the speaker's effectiveness",'Rating',null,'Speaker',5,true,1],
                ['Rate the overall organization of the event','Rating',null,'Organization',5,true,2],
                ['What are your key takeaways?','ShortText',null,'Overall Event',null,false,3],
                ['How did you learn about this event?','MultipleChoice',
                  ['Email','Social media','Department announcement','Colleague'],'Overall Event',null,true,4],
                ['What could be improved for future events?','ShortText',null,'Overall Event',null,false,5],
            ]],
            ['Speaker Evaluation', 'Focused on speaker delivery and content', [
                ["Rate the speaker's mastery of the topic",'Rating',null,'Speaker',5,true,1],
                ['Rate the clarity of the presentation','Rating',null,'Speaker',5,true,2],
                ['Comments on the speaker','ShortText',null,'Speaker',null,false,3],
            ]],
            ['Venue Evaluation', 'Focused on venue suitability and facilities', [
                ['Rate the suitability of the venue','Rating',null,'Venue',5,true,1],
                ['Rate the facilities provided','Rating',null,'Facilities',5,true,2],
                ['Comments on the venue','ShortText',null,'Venue',null,false,3],
            ]],
        ];

        foreach ($blueprints as [$name, $description, $questions]) {
            $template = SurveyTemplate::firstOrCreate(
                ['created_by' => 1, 'template_name' => $name],
                ['description' => $description, 'is_system' => true]
            );

            // Repair a template seeded before is_system existed.
            if (! $template->is_system) {
                $template->update(['is_system' => true]);
            }

            if ($template->questions()->exists()) continue;

            foreach ($questions as [$text,$type,$options,$category,$scale,$required,$pos]) {
                SurveyTemplateQuestion::create([
                    'template_id'    => $template->template_id,
                    'question_text'  => $text,
                    'question_type'  => $type,
                    'options_json'   => $options,
                    'category'       => $category,
                    'category_order' => $order($category),
                    'rating_scale'   => $scale,
                    'is_required'    => $required,
                    'display_order'  => $pos,
                ]);
            }
        }
    }
}
