<?php

namespace App\Services\Chat;

use Illuminate\Support\Facades\Storage;
use Namu\WireChat\Models\Attachment;
use Namu\WireChat\Models\Message;

final class AttachmentService
{
    public function authorized(int $id, ?int $conversationId = null): Attachment
    {
        $attachment = Attachment::findOrFail($id);
        $message = $attachment->attachable;
        abort_unless($message instanceof Message && $message->conversation, 404);
        abort_unless(auth()->user()?->belongsToConversation($message->conversation), 403);
        abort_if($conversationId !== null && $message->conversation_id !== $conversationId, 403);
        abort_unless(self::validPath($attachment->file_path), 404);

        return $attachment;
    }

    public static function validPath(?string $path): bool
    {
        return $path !== null && str_starts_with($path, 'attachments/')
            && ! preg_match('~(?:^|/)\.\.?(?:/|$)|//|/$|\\\\|[\x00-\x1f\x7f]~', $path);
    }

    public function download(int $id)
    {
        $attachment = $this->authorized($id);
        $disk = Storage::disk(config('wirechat.attachments.storage_disk'));
        $path = $attachment->file_path;
        if (! $disk->fileExists($path)) {
            // Older messages may still reference the original WireChat disk.
            $disk = Storage::disk('public');
            abort_unless($disk->fileExists($path), 404);
        }

        $name = $attachment->original_name;
        abort_if(blank($name) || preg_match('~[/\\\\\x00-\x1f\x7f]~', $name), 404);

        return $disk->download($path, $name, ['Cache-Control' => 'private, no-store']);
    }

    public function delete(int $id, int $conversationId): void
    {
        $attachment = $this->authorized($id, $conversationId);
        $disk = Storage::disk(config('wirechat.attachments.storage_disk'));
        if ($disk->exists($attachment->file_path)) {
            abort_unless($disk->delete($attachment->file_path), 500, 'Impossibile eliminare il file.');
        }
        $attachment->delete();
        // Keep the message and its replies; only the selected document is removed.
        broadcast(new \App\Events\ChatAttachmentRemoved($conversationId));
    }
}
