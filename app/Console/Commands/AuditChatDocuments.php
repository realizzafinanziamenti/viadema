<?php

namespace App\Console\Commands;

use App\Services\Chat\AttachmentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Namu\WireChat\Models\Attachment;
use Namu\WireChat\Models\Message;

class AuditChatDocuments extends Command
{
    protected $signature = 'chat:audit-documents {--id= : ID di un singolo allegato}';

    protected $description = 'Controlla in sola lettura associazioni e disponibilità dei documenti chat';

    public function handle(): int
    {
        $query = Attachment::where('attachable_type', (new Message)->getMorphClass())
            ->with('attachable.conversation');
        if ($this->option('id') !== null) {
            $query->whereKey($this->option('id'));
        }

        $count = 0;
        foreach ($query->lazyById() as $attachment) {
            $count++;
            if (! $attachment->attachable?->conversation) {
                $this->line("{$attachment->id} messaggio o conversazione assente");

                continue;
            }

            if (! AttachmentService::validPath($attachment->file_path)) {
                $this->line("{$attachment->id} percorso non valido");

                continue;
            }

            $states = [];
            foreach ([config('wirechat.attachments.storage_disk'), 'public'] as $diskName) {
                $disk = Storage::disk($diskName);
                try {
                    $state = 'assente';
                    if ($disk->fileExists($attachment->file_path)) {
                        $stream = $disk->readStream($attachment->file_path);
                        $state = is_resource($stream) ? 'leggibile' : 'illeggibile';
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                } catch (FilesystemException) {
                    $state = 'errore storage';
                }
                $states[] = "$diskName=$state";
            }
            $this->line($attachment->id.' '.implode(' ', $states));
        }

        $this->info("Allegati esaminati: $count");

        return self::SUCCESS;
    }
}
