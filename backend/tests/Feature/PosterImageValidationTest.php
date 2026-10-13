<?php
namespace Tests\Feature;

use Tests\TestCase;
use Tests\Support\UsesEunifySchema;
use App\Models\{User, Role, Event, EventCategory, EventAttachment};
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\UploadedFile;

/**
 * ADVISER ITEM 2 — POSTER / EVENT IMAGE VALIDATION.
 *
 * TECHNICAL validation only: is the uploaded file actually a working PNG or
 * JPEG? Nothing here inspects what the image depicts — no moderation, no
 * classification, no external service.
 *
 * The existing size and MIME checks already rejected an obviously wrong type.
 * What they did not catch was a file carrying a correct magic-byte signature
 * that is then truncated or corrupt, which passed upload and failed later at
 * render time.
 */
class PosterImageValidationTest extends TestCase
{
    use UsesEunifySchema;

    private function organizer(string $email = 'own.img@mseuf.edu.ph'): User
    {
        $u = User::create([
            'first_name' => 'T', 'last_name' => 'User', 'email' => $email,
            'employee_number' => 'E' . substr(md5($email), 0, 6),
            'password_hash' => Hash::make('Password123'),
            'account_type' => 'Faculty', 'account_status' => 'Active',
        ]);
        $u->roles()->attach(Role::firstOrCreate(['role_name' => 'Organizer'])->role_id,
            ['assigned_at' => now()]);
        return $u->fresh('roles');
    }

    private function event(User $owner): Event
    {
        return Event::create([
            'organizer_id' => $owner->user_id,
            'category_id'  => EventCategory::firstOrCreate(['category_name' => 'Seminar'])->category_id,
            'title' => 'Poster Event', 'description' => 'd',
            'event_mode' => 'On-Ground', 'venue_text' => 'Hall',
            'start_datetime' => now()->addDays(3), 'end_datetime' => now()->addDays(3)->addHours(3),
            'visibility_type' => 'Public', 'event_status' => 'Draft',
            'enable_registration' => false,
        ]);
    }

    /**
     * Real, decodable image fixtures held as base64 rather than generated.
     *
     * Generating them with imagecreatetruecolor() would make the whole test
     * class depend on ext-gd being installed on whichever machine runs it.
     * The validation under test uses getimagesize(), which is PHP core, so the
     * tests should not need GD either. These are genuine 4x4 files.
     */
    private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAIAAAAmkwkpAAAAEElEQVR4nGM4IWcDRwzEcQDgQxIh0JD36gAAAABJRU5ErkJggg==';

    private const JPEG_B64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAoHBwgHBgoICAgLCgoLDhgQDg0NDh0VFhEYIx8lJCIfIiEmKzcvJik0KSEiMEExNDk7Pj4+JS5ESUM8SDc9Pjv/2wBDAQoLCw4NDhwQEBw7KCIoOzs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozs7Ozv/wAARCAAEAAQDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDlKKKK+mPmj//Z';

    private function fixture(string $b64, string $name, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'fx');
        file_put_contents($path, base64_decode($b64));
        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function realPng(string $name = 'poster.png'): UploadedFile
    {
        return $this->fixture(self::PNG_B64, $name, 'image/png');
    }

    private function realJpeg(string $name = 'poster.jpg'): UploadedFile
    {
        return $this->fixture(self::JPEG_B64, $name, 'image/jpeg');
    }

    /** Writes arbitrary bytes under an image filename. */
    private function fakeFile(string $bytes, string $name, string $claimedMime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'fake');
        file_put_contents($path, $bytes);
        return new UploadedFile($path, $name, $claimedMime, null, true);
    }

    private function upload(User $u, Event $e, UploadedFile $f)
    {
        return $this->actingAs($u, 'sanctum')
            ->post("/api/v1/events/{$e->event_id}/attachments",
                ['purpose' => 'poster', 'file' => $f]);
    }

    // ---- Accepted --------------------------------------------------------

    public function test_a_valid_png_is_accepted(): void
    {
        $u = $this->organizer(); $e = $this->event($u);
        $this->upload($u, $e, $this->realPng())->assertCreated();

        $this->assertSame(1, EventAttachment::where('event_id', $e->event_id)
            ->where('purpose', 'poster')->count());
    }

    public function test_a_valid_jpeg_is_accepted(): void
    {
        $u = $this->organizer('own2.img@mseuf.edu.ph'); $e = $this->event($u);
        $this->upload($u, $e, $this->realJpeg())->assertCreated();
    }

    /** The stored extension comes from the verified type, not the filename. */
    public function test_the_stored_extension_is_derived_from_the_verified_type(): void
    {
        $u = $this->organizer('own3.img@mseuf.edu.ph'); $e = $this->event($u);
        // A genuine PNG whose filename claims something else entirely.
        $this->upload($u, $e, $this->realPng('poster.PHTML'))->assertCreated();

        $stored = EventAttachment::where('event_id', $e->event_id)->first()->stored_path;
        $this->assertStringEndsWith('.png', $stored);
        $this->assertStringNotContainsString('phtml', strtolower($stored));
    }

    // ---- Rejected --------------------------------------------------------

    public function test_a_non_image_renamed_to_png_is_rejected(): void
    {
        $u = $this->organizer('own4.img@mseuf.edu.ph'); $e = $this->event($u);

        $this->upload($u, $e, $this->fakeFile('%PDF-1.4 not an image at all', 'poster.png', 'image/png'))
            ->assertStatus(422);

        $this->assertSame(0, EventAttachment::where('event_id', $e->event_id)->count());
    }

    /**
     * THE GAP THIS FIXES.
     *
     * A PNG signature followed by a truncated IHDR chunk. finfo reports this
     * as image/png, so it PASSES the pre-existing MIME allowlist — it is
     * exactly the file the old validation let through. getimagesize() cannot
     * parse it, so the decode check is what rejects it.
     */
    public function test_a_file_that_sniffs_as_png_but_cannot_be_decoded_is_rejected(): void
    {
        $u = $this->organizer('own5.img@mseuf.edu.ph'); $e = $this->event($u);

        $truncated = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR" . str_repeat("\x00", 8);

        $this->upload($u, $e, $this->fakeFile($truncated, 'poster.png', 'image/png'))
            ->assertStatus(422);

        $this->assertSame(0, EventAttachment::where('event_id', $e->event_id)->count());
    }

    /** A signature followed by nulls decodes to 0x0, which is not an image. */
    public function test_an_image_with_zero_dimensions_is_rejected(): void
    {
        $u = $this->organizer('own5b.img@mseuf.edu.ph'); $e = $this->event($u);

        $zeroDim = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 40);

        $this->upload($u, $e, $this->fakeFile($zeroDim, 'poster.png', 'image/png'))
            ->assertStatus(422);
    }

    public function test_an_empty_file_is_rejected(): void
    {
        $u = $this->organizer('own6.img@mseuf.edu.ph'); $e = $this->event($u);
        $this->upload($u, $e, $this->fakeFile('', 'poster.png', 'image/png'))
            ->assertStatus(422);
    }

    public function test_a_text_file_with_an_image_extension_is_rejected(): void
    {
        $u = $this->organizer('own7.img@mseuf.edu.ph'); $e = $this->event($u);
        $this->upload($u, $e, $this->fakeFile('just plain text', 'poster.jpg', 'image/jpeg'))
            ->assertStatus(422);
    }

    public function test_an_oversized_file_is_rejected(): void
    {
        $u = $this->organizer('own8.img@mseuf.edu.ph'); $e = $this->event($u);

        $maxMb = (int) config('eunify.max_upload_mb');
        $big   = $this->fakeFile(str_repeat('A', ($maxMb + 1) * 1024 * 1024), 'poster.png', 'image/png');

        $this->upload($u, $e, $big)->assertStatus(422);
    }

    // ---- Unchanged behaviour --------------------------------------------

    /** Non-poster purposes keep their existing document rules. */
    public function test_budget_documents_are_not_subject_to_image_decoding(): void
    {
        $u = $this->organizer('own9.img@mseuf.edu.ph'); $e = $this->event($u);

        $pdf = $this->fakeFile("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n%%EOF",
            'budget.pdf', 'application/pdf');

        $this->actingAs($u, 'sanctum')
            ->post("/api/v1/events/{$e->event_id}/attachments",
                ['purpose' => 'budget_document', 'file' => $pdf])
            ->assertCreated();
    }
}
