<?php

namespace App\Actions\Screenshots;

use App\Audit\Actor;
use App\Audit\AuditRecorder;
use App\Models\KeyScreenshot;
use App\Models\Project;
use App\Models\TranslationKey;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AddKeyScreenshot
{
    public function __construct(private AuditRecorder $audit) {}

    /**
     * @param  string|null  $uploadedBy  the user id stored with the picture (a token's creator for API uploads)
     *
     * @throws InvalidArgumentException when the key already has the maximum number of screenshots
     * @throws RuntimeException when the disk refuses the file
     */
    public function handle(Project $project, TranslationKey $key, UploadedFile $file, ?string $uploadedBy, Actor $actor): KeyScreenshot
    {
        // shortcut: count, then insert; two uploads at the same moment can pass 10. Fine for a soft limit.
        if (KeyScreenshot::where('key_id', $key->id)->count() >= KeyScreenshot::MAX_PER_KEY) {
            throw new InvalidArgumentException('A key can have at most '.KeyScreenshot::MAX_PER_KEY.' screenshots.');
        }

        // shortcut: 10 per key but no total per project; add a quota if disk use becomes a problem.
        // The file is written first; if the record cannot be saved, it is removed again.
        $path = $file->store("screenshots/{$project->id}", ['disk' => config('filesystems.screenshots'), 'visibility' => 'private']);

        if ($path === false) {
            throw new RuntimeException('The screenshot could not be stored.');
        }

        // Control characters would break the Content-Disposition header when the file is served.
        $name = mb_substr(preg_replace('/[\p{C}\/\\\\]+/u', '', $file->getClientOriginalName()) ?: 'screenshot', 0, 200);

        try {
            return DB::transaction(function () use ($project, $key, $file, $path, $name, $uploadedBy, $actor) {
                $screenshot = KeyScreenshot::create([
                    'project_id' => $project->id,
                    'key_id' => $key->id,
                    'path' => $path,
                    'name' => $name,
                    'mime' => $file->getMimeType(),
                    'size' => $file->getSize(),
                    'uploaded_by' => $uploadedBy,
                ]);

                $this->audit->record(
                    action: 'key.screenshot_added',
                    actor: $actor,
                    subject: ['type' => 'translation_key', 'id' => $key->id, 'label' => $key->label()],
                    changes: AuditRecorder::diff([], ['screenshot' => $name]),
                    teamId: $project->team_id,
                    projectId: $project->id,
                );

                return $screenshot;
            });
        } catch (Throwable $exception) {
            KeyScreenshot::disk()->delete($path);

            throw $exception;
        }
    }
}
