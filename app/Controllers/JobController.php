<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Controller;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\Sanitizer;
use App\Models\Credit;
use App\Models\Job;
use App\Models\Package;
use App\Models\Setting;
use App\Models\User;
use App\Models\Video;
use App\Services\JobService;
use App\Services\Languages;
use Throwable;

final class JobController extends Controller
{

    /** Kept in sync with the lyrics box's maxlength in Views/home/index.php. */
    private const MAX_LYRICS_LENGTH = 10000;

    /** Kept in sync with MAX_UPLOAD_BYTES in public/assets/js/home.js. */
    private const MAX_UPLOAD_BYTES = 200 * 1024 * 1024;

    /**
     * Audio and video formats ffmpeg reads; kept in sync with the file
     * picker's accept list in Views/home/index.php.
     */
    private const UPLOAD_EXTENSIONS = [
        'mp3', 'wav', 'flac', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'wma', 'aif', 'aiff', 'amr',
        'mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'wmv', 'flv', '3gp', 'mpeg', 'mpg',
    ];

    private JobService $jobService;

    public function __construct()
    {
        $this->jobService = new JobService();
    }

    public function index(Request $request): void
    {
        $jobs = Job::where(['user_id' => Auth::id()], 'created_at DESC');

        $this->view('jobs/index', [
            'pageTitle' => 'My Videos',
            'jobs' => $jobs,
            'credits' => Credit::balance((int) Auth::id()),
        ]);
    }

    public function create(Request $request): void
    {
        $this->requireCsrf($request);
        $this->rateLimit($request, 'job_create', 10, 600);

        $userId = Auth::id();

        $owner = $userId !== null ? User::find($userId) : null;

        if ($owner !== null && !User::emailIsVerified($owner)) {
            $this->json([
                'success' => false,
                'message' => 'Please confirm your email first: click the link we sent to ' . $owner['email']
                    . '. Use "Resend" at the top of the page if you can\'t find it.',
            ], 403);
        }

        // 402 (not 422/403) so the frontend can tell "you're out of
        // credits, go buy more" apart from a validation or auth failure and
        // redirect to /pricing instead of showing an inline form error.
        if ($userId !== null && Credit::balance($userId) <= 0) {
            $this->json(['success' => false, 'message' => 'You are out of credits. Please purchase more to continue.'], 402);
        }

        $this->rejectOversizedRequest();

        $source = (string) $request->input('source', 'youtube') === 'upload' ? 'upload' : 'youtube';
        $youtubeUrl = trim((string) $request->input('youtube_url', ''));
        $keepVocals = (bool) $request->input('keep_vocals', false);
        $language = (string) $request->input('language', 'auto');
        $upload = null;

        if (!in_array($language, Languages::codes(), true)) {
            $language = 'auto';
        }

        if ($source === 'upload') {
            $upload = $this->validatedUpload();
            $youtubeUrl = '';
        } elseif (!Sanitizer::isYoutubeUrl($youtubeUrl)) {
            $this->json(['success' => false, 'message' => 'Please provide a valid YouTube video URL.'], 422);
        }

        $lyrics = Sanitizer::multiline($request->input('lyrics', ''));

        if ($lyrics !== null && mb_strlen($lyrics) > self::MAX_LYRICS_LENGTH) {
            $this->json(['success' => false, 'message' => 'Lyrics can be at most 10,000 characters.'], 422);
        }

        if ($lyrics !== null && self::lyricsLookTooShort($lyrics)) {
            $this->json(['success' => false, 'message' => 'That looks like a title, not the full lyrics. Paste all the lyrics (one line per sung line), or turn this option off and we\'ll find them for you.'], 422);
        }

        $maxSeconds = (int) Setting::get('max_video_length_seconds', '600');

        try {
            // 'auto' means "use whatever Settings has configured" — null here
            // rather than the literal string keeps buildJobConfig() from
            // needing to special-case it twice.
            $job = $this->jobService->create($youtubeUrl, $keepVocals, $userId, $language === 'auto' ? null : $language, $lyrics, $upload);
        } catch (Throwable $e) {
            Logger::error('Failed to create job', ['error' => $e->getMessage()]);
            $this->json(['success' => false, 'message' => 'Could not start the job. Please try again.'], 500);
        }

        if ($userId !== null) {
            Credit::consumeForJob($userId, (int) $job['id']);
        }

        $this->json([
            'success' => true,
            'job_id' => (int) $job['id'],
            'max_duration_seconds' => $maxSeconds,
        ]);
    }

    /**
     * A request bigger than PHP's post_max_size arrives with $_POST and
     * $_FILES both empty, which would otherwise read as "no YouTube URL".
     */
    private function rejectOversizedRequest(): void
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        $limit = self::iniBytes((string) ini_get('post_max_size'));

        if ($limit > 0 && $length > $limit) {
            $this->json([
                'success' => false,
                'message' => 'That file is too big for the server (limit ' . (int) round($limit / 1048576) . ' MB).',
            ], 413);
        }
    }

    /**
     * @return array{tmp_path: string, original_name: string, extension: string}
     */
    private function validatedUpload(): array
    {
        $file = $_FILES['song_file'] ?? null;
        $error = is_array($file) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            $limit = self::iniBytes((string) ini_get('upload_max_filesize'));
            $this->json([
                'success' => false,
                'message' => 'That file is too big for the server (limit ' . (int) round($limit / 1048576) . ' MB).',
            ], 413);
        }

        if ($error === UPLOAD_ERR_NO_FILE) {
            $this->json(['success' => false, 'message' => 'Please choose a song file to upload.'], 422);
        }

        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            Logger::error('Song upload failed', ['php_upload_error' => $error]);
            $this->json(['success' => false, 'message' => 'The upload did not finish. Please try again.'], 422);
        }

        if ((int) $file['size'] > self::MAX_UPLOAD_BYTES) {
            $this->json(['success' => false, 'message' => 'Files can be at most 200 MB.'], 413);
        }

        $originalName = (string) $file['name'];
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        // Both the name and the content: the extension picks how ffmpeg
        // reads it, and the content check stops a renamed non-media file.
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);

        if (
            !in_array($extension, self::UPLOAD_EXTENSIONS, true)
            || !(str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/') || $mime === 'application/ogg')
        ) {
            $this->json([
                'success' => false,
                'message' => 'That doesn\'t look like an audio or video file. Try MP3, WAV, FLAC, M4A or MP4.',
            ], 422);
        }

        return [
            'tmp_path' => (string) $file['tmp_name'],
            'original_name' => $originalName,
            'extension' => $extension,
        ];
    }

    /**
     * Pasted "lyrics" that are really just a title or a line: used as the
     * whole song, they make a video with a few words in it (job 498).
     * .lrc timestamps and tags don't count. The character test lets
     * languages written without spaces through. Kept in sync with
     * lyricsLookTooShort() in public/assets/js/home.js.
     */
    private static function lyricsLookTooShort(string $lyrics): bool
    {
        $lines = [];

        foreach (preg_split('/\R/u', $lyrics) ?: [] as $line) {
            $line = trim((string) preg_replace('/\[[^\]]*\]/u', '', $line));

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        $joined = implode(' ', $lines);
        $words = count(preg_split('/\s+/u', $joined, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return count($lines) < 3 || ($words < 15 && mb_strlen($joined) < 40);
    }

    /** "200M" (php.ini shorthand) in bytes. */
    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public function show(Request $request): void
    {
        $id = Sanitizer::int($request->param('id'));
        $job = Job::find($id);

        if ($job === null || !$this->ownsJob($job)) {
            http_response_code(404);
            $this->view('jobs/not-found', ['pageTitle' => 'Job Not Found']);

            return;
        }

        // Shown under the finished video, when someone is happiest with it.
        $credits = Credit::balance((int) Auth::id());
        $packages = $credits <= 0 && Setting::paymentsOpenTo(Auth::isAdmin()) ? Package::activeOrdered() : [];

        $this->view('jobs/show', [
            'pageTitle' => $job['title'] ?? 'Processing',
            'pageScript' => $packages === [] ? 'js/job-progress.js' : ['js/pricing.js', 'js/job-progress.js'],
            'credits' => $credits,
            'packages' => $packages,
            'usedUpMessage' => Credit::usedUpMessage((int) Auth::id()),
            'job' => $job,
            'stages' => Job::pipelineStages(),
            // The step-by-step worker log is operator diagnostics, not
            // something a normal user should see — hidden here and stripped
            // from the status payload in status() below.
            'isAdmin' => Auth::isAdmin(),
        ]);
    }

    public function status(Request $request): void
    {
        $id = Sanitizer::int($request->param('id'));
        $job = Job::find($id);

        if ($job === null || !$this->ownsJob($job)) {
            $this->json(['success' => false, 'message' => 'Job not found.'], 404);
        }

        $status = $this->jobService->getStatus($id);

        // The verbose worker log is for operators only.
        if (!Auth::isAdmin()) {
            $status['logs'] = [];
        }

        $this->json(['success' => true, ...$status]);
    }

    /**
     * Streams a generated background image from storage/jobs/{id}/ — that
     * directory is outside the webroot on purpose, so this is the only way
     * the browser can reach these files.
     */
    public function image(Request $request): void
    {
        $jobId = Sanitizer::int($request->param('id'));
        $job = Job::find($jobId);

        if ($job === null || !$this->ownsJob($job)) {
            Response::notFound();
        }

        $filename = Sanitizer::filePathSegment((string) $request->param('filename'));

        if ($filename === '' || !preg_match('/\.(png|jpe?g|webp)$/i', $filename)) {
            Response::notFound();
        }

        $path = Config::get('paths.jobs') . '/' . $jobId . '/' . $filename;
        $realJobDir = realpath(Config::get('paths.jobs') . '/' . $jobId);
        $realPath = realpath($path);

        if ($realPath === false || $realJobDir === false || !str_starts_with($realPath, $realJobDir)) {
            Response::notFound();
        }

        $mime = match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };

        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($realPath));
        readfile($realPath);
        exit;
    }

    /**
     * Inline video preview — supports HTTP Range requests so the HTML5
     * <video> element can seek without downloading the whole file first.
     */
    public function video(Request $request): void
    {
        $jobId = Sanitizer::int($request->param('id'));
        $this->streamVideo($jobId, inline: true);
    }

    public function download(Request $request): void
    {
        $jobId = Sanitizer::int($request->param('id'));
        $this->streamVideo($jobId, inline: false);
    }

    private function streamVideo(int $jobId, bool $inline): void
    {
        $job = Job::find($jobId);

        if ($job === null || !$this->ownsJob($job)) {
            Response::notFound('Video not found.');
        }

        $video = Video::forJob($jobId);

        if ($video === null || !is_file($video['file_path'])) {
            Response::notFound('Video not found.');
        }

        $path = $video['file_path'];
        $size = filesize($path);
        $start = 0;
        $end = $size - 1;

        header('Accept-Ranges: bytes');
        header('Content-Type: video/mp4');

        $disposition = $inline ? 'inline' : 'attachment';
        header('Content-Disposition: ' . $disposition . '; filename="karaoke-' . $jobId . '.mp4"');

        $range = $_SERVER['HTTP_RANGE'] ?? null;

        if ($range !== null && preg_match('/bytes=(\d*)-(\d*)/', $range, $matches) === 1) {
            $start = $matches[1] === '' ? 0 : (int) $matches[1];
            $end = $matches[2] === '' ? $size - 1 : (int) $matches[2];
            $end = min($end, $size - 1);

            http_response_code(206);
            header("Content-Range: bytes {$start}-{$end}/{$size}");
        }

        header('Content-Length: ' . ($end - $start + 1));

        $handle = fopen($path, 'rb');
        fseek($handle, $start);
        $remaining = $end - $start + 1;
        $chunkSize = 1024 * 1024;

        while ($remaining > 0 && !feof($handle)) {
            $read = (int) min($chunkSize, $remaining);
            echo fread($handle, $read);
            flush();
            $remaining -= $read;
        }

        fclose($handle);
        exit;
    }

    /**
     * @param array<string, mixed> $job
     */
    private function ownsJob(array $job): bool
    {
        return Auth::isAdmin() || (int) $job['user_id'] === Auth::id();
    }
}
