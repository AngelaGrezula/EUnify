<?php
namespace App\Services;

use App\Models\{Event, EventAttachment};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Private file storage.
 *
 * Files go to storage/app/private and are served only through a policy-checked
 * controller action. They are never placed on a public disk, because a
 * guessable public URL would leak budget documents and attendance reports.
 *
 * IMPORTANT: a 'budget_document' is stored and nothing more. The system does
 * not read, parse, itemize, or total its contents - budget proposal creation
 * is out of scope. Likewise 'online_attendance_report' is stored only; it is
 * never parsed and identities are never matched from it.
 */
class FileStorageService
{
    public function store(Event $event, UploadedFile $file, string $purpose, int $uploaderId): EventAttachment
    {
        $this->validateFile($file, $purpose);

        // MULTIPLE POSTERS ARE ALLOWED. An event can have a series of poster
        // images that participants page through, so a new poster APPENDS.
        //
        // The budget document stays single: it is one file that gets revised,
        // and keeping several would make it ambiguous which one is current.
        //
        // The certificate template is single for a stronger reason: exactly one
        // background is referenced by event_certificates.template_path, so a
        // replaced file is unreachable the moment the new path is saved. Left
        // behind it would be an orphan on disk with a row nothing points at.
        // Replacing in place keeps the storage and the configuration in step.
        if (in_array($purpose, ['budget_document', 'certificate_template'], true)) {
            $existing = EventAttachment::where('event_id', $event->event_id)->where('purpose', $purpose)->get();
            foreach ($existing as $old) {
                Storage::disk('local')->delete($old->stored_path);
                $old->delete();
            }
        }

        // The user's filename is never trusted; a UUID is generated, and the
        // extension is derived from the verified type rather than the filename.
        $extension = $this->safeExtension($file, $purpose);
        $path      = "private/events/{$event->event_id}/" . Str::uuid() . '.' . $extension;
        Storage::disk('local')->put($path, file_get_contents($file->getRealPath()));

        $attachment = EventAttachment::create([
            'event_id'          => $event->event_id,
            'purpose'           => $purpose,
            'original_filename' => $file->getClientOriginalName(),
            'stored_path'       => $path,
            'mime_type'         => $file->getMimeType(),
            'file_size_bytes'   => $file->getSize(),
            'uploaded_by'       => $uploaderId,
        ]);

        ActivityLogger::log('attachment.uploaded', 'Events',
            "Uploaded {$purpose}: {$file->getClientOriginalName()}",
            $uploaderId, 'EventAttachment', $attachment->attachment_id);

        return $attachment;
    }

    /** MIME types we will accept as a poster, mapped to the extension we store. */
    protected const IMAGE_EXTENSIONS = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
    ];

    /**
     * Spellings of the same two formats.
     *
     * JFIF IS A NORMAL JPEG - it is the ordinary interchange container, and a
     * plain .jpg from any camera or editor carries a JFIF marker. Some servers
     * report image/jpg or image/pjpeg for the same bytes. Normalising these to
     * the canonical type means a valid photo is never rejected over spelling,
     * while a file that is not an image still fails the decode check below.
     */
    protected const MIME_ALIASES = [
        'image/jpg'     => 'image/jpeg',
        'image/pjpeg'   => 'image/jpeg',
        'image/jfif'    => 'image/jpeg',
        'image/x-png'   => 'image/png',
    ];

    protected function canonicalMime(?string $mime): string
    {
        $mime = strtolower((string) $mime);
        return self::MIME_ALIASES[$mime] ?? $mime;
    }

    /** Guards against a decompression-bomb image that is small on disk. */
    protected const MAX_IMAGE_PIXELS = 50_000_000;   // 50 MP

    /**
     * Bytes from a PHP ini shorthand ("2M", "8M", "512K", "-1").
     */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') return PHP_INT_MAX;

        $unit = strtolower(substr($value, -1));
        $num  = (int) $value;

        return match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };
    }

    /**
     * The limit that ACTUALLY applies, in bytes.
     *
     * The smallest of the application limit, PHP's upload_max_filesize and
     * PHP's post_max_size. Advertising 10 MB while PHP caps uploads at 2 MB is
     * how a user ends up staring at a rejection that the application never
     * issued, so the effective figure is computed rather than assumed.
     *
     * NOTE: a reverse proxy can impose a lower limit still (nginx defaults
     * client_max_body_size to 1m) and PHP cannot see it. That one is covered in
     * docs/01_SETUP_GUIDE.md because it lives outside this repository.
     */
    public static function effectiveMaxBytes(): int
    {
        return min(
            (int) config('eunify.max_upload_mb') * 1024 * 1024,
            self::iniBytes((string) ini_get('upload_max_filesize')),
            self::iniBytes((string) ini_get('post_max_size')),
        );
    }

    protected function validateFile(UploadedFile $file, string $purpose): void
    {
        $maxBytes = config('eunify.max_upload_mb') * 1024 * 1024;
        if ($file->getSize() > $maxBytes) {
            $this->fail(422, 'FILE_TOO_LARGE', 'Maximum file size is ' . config('eunify.max_upload_mb') . ' MB.');
        }

        // getMimeType() reads the file's magic bytes, not the filename, so a
        // .png that is really a PDF is already rejected here.
        $allowed = config("eunify.allowed_mimes.{$purpose}", []);
        if (! in_array($this->canonicalMime($file->getMimeType()), $allowed, true)) {
            $this->fail(422, 'INVALID_FILE_TYPE', "That file type is not accepted for {$purpose}.");
        }

        // Purposes whose content we can meaningfully verify beyond the sniff.
        if (in_array($purpose, self::IMAGE_PURPOSES, true)) {
            $this->assertDecodableImage($file);
        } else {
            $this->assertReadableDocument($file);
        }
    }

    /** Upload purposes whose payload must be a real, decodable image. */
    protected const IMAGE_PURPOSES = ['poster', 'certificate_template'];

    /**
     * Documents: verify the content matches the declared type.
     *
     * Deliberately shallow. We check the leading signature bytes agree with the
     * sniffed MIME and that the file is not empty. We do NOT parse the document,
     * run OCR, or inspect meaning - that is out of scope and would be a
     * different kind of system entirely.
     *
     * The value here is catching the common real failure: an executable or an
     * unrelated format renamed to .pdf or .docx. finfo already sniffs content,
     * so this mainly guards the cases where a container format could carry
     * something unexpected.
     */
    protected function assertReadableDocument(UploadedFile $file): void
    {
        $handle = @fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            $this->fail(422, 'UNREADABLE_FILE', 'That file could not be read.');
        }

        $head = (string) fread($handle, 8);
        fclose($handle);

        if ($head === '') {
            $this->fail(422, 'EMPTY_FILE', 'That file is empty.');
        }

        $mime = $file->getMimeType();

        // PDFs must actually begin with the PDF header.
        if ($mime === 'application/pdf' && ! str_starts_with($head, '%PDF-')) {
            $this->fail(422, 'INVALID_DOCUMENT',
                'That file claims to be a PDF but does not begin with a PDF header.');
        }

        // DOCX and XLSX are ZIP containers; both must start with the ZIP magic.
        $zipBacked = [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
        if (in_array($mime, $zipBacked, true) && ! str_starts_with($head, "PK\x03\x04")) {
            $this->fail(422, 'INVALID_DOCUMENT',
                'That Office file appears to be corrupted.');
        }

        // Never accept something that sniffs as a script or executable, whatever
        // the field or the filename says.
        $neverAllowed = ['text/x-php','application/x-httpd-php','application/x-executable',
                         'application/x-sharedlib','application/x-dosexec','text/x-shellscript'];
        if (in_array($mime, $neverAllowed, true)) {
            $this->fail(422, 'INVALID_FILE_TYPE', 'That file type is not accepted.');
        }
    }

    /**
     * A poster must be an image that actually decodes.
     *
     * Magic-byte sniffing alone is not enough: a file can carry a valid PNG
     * signature and then be truncated or corrupt, which passes the MIME check
     * and fails later at render time. getimagesize() parses the header for
     * real, so a file only gets stored if it can be read back as an image.
     *
     * Deliberately technical only. No content moderation, no classification -
     * the question is "is this a working image?", nothing about what it depicts.
     */
    protected function assertDecodableImage(UploadedFile $file): void
    {
        $info = @getimagesize($file->getRealPath());

        if ($info === false || empty($info[0]) || empty($info[1])) {
            $this->fail(422, 'INVALID_IMAGE',
                'That file is not a readable image. It may be corrupted or renamed from another format.');
        }

        $detected = $this->canonicalMime($info['mime'] ?? null);
        if (! isset(self::IMAGE_EXTENSIONS[$detected])) {
            $this->fail(422, 'INVALID_IMAGE',
                'Posters must be PNG or JPEG images.');
        }

        // The decoded type must agree with the sniffed type. A disagreement
        // means the two parsers read the file differently, which is exactly
        // the ambiguity an upload filter should refuse.
        if ($detected !== $this->canonicalMime($file->getMimeType())) {
            $this->fail(422, 'INVALID_IMAGE',
                'That image could not be verified. Please re-save it as a PNG or JPEG and try again.');
        }

        if (($info[0] * $info[1]) > self::MAX_IMAGE_PIXELS) {
            $this->fail(422, 'IMAGE_TOO_LARGE',
                'That image has too many pixels. Please use an image under 50 megapixels.');
        }
    }

    /**
     * The stored extension comes from the VERIFIED type, never from the
     * client's filename - otherwise a verified PNG could still be written to
     * disk as evil.phtml because that is what the uploader called it.
     */
    protected function safeExtension(UploadedFile $file, string $purpose): string
    {
        if (in_array($purpose, self::IMAGE_PURPOSES, true)) {
            return self::IMAGE_EXTENSIONS[$this->canonicalMime($file->getMimeType())] ?? 'bin';
        }

        // Documents: derive from the VERIFIED mime where we know it, so a
        // legitimate .docx cannot be stored as .php because that is what the
        // uploader named it.
        $byMime = [
            'application/pdf' => 'pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/msword' => 'doc',
            'application/vnd.ms-excel' => 'xls',
            'text/csv' => 'csv',
        ];
        $canonical = $this->canonicalMime($file->getMimeType());
        if (isset($byMime[$canonical])) {
            return $byMime[$canonical];
        }

        $ext = strtolower($file->getClientOriginalExtension());
        return preg_match('/^[a-z0-9]{1,8}$/', $ext) ? $ext : 'bin';
    }

    protected function fail(int $status, string $code, string $message): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false, 'error' => ['code' => $code, 'message' => $message],
        ], $status));
    }
}
