<?php

declare(strict_types=1);

namespace Modules\Core\Email;

use App\Kernel\Dtos\EmailAttachmentDTO;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Attachment bytes never travel inside the queue payload (queues have size limits and payloads are visible
 * in job tables). They are parked on the private disk under the tenant's own folder, referenced by the job,
 * and deleted once the email has gone out or has finally failed.
 */
final class StagedAttachments
{
    /** @param list<EmailAttachmentDTO> $files @return list<array{path:string,filename:string,mime:string}> */
    public function stage(string $tenantId, array $files): array
    {
        $out = [];
        foreach ($files as $f) {
            $path = "tenants/{$tenantId}/mail-staging/".Str::random(40);   // server-chosen name, never the client's
            Storage::disk($this->disk())->put($path, $f->contents);
            $out[] = ['path' => $path, 'filename' => $f->filename, 'mime' => $f->mimeType];
        }

        return $out;
    }

    /** @param list<array{path:string,filename:string,mime:string}> $staged @return list<EmailAttachmentDTO> */
    public function load(string $tenantId, array $staged): array
    {
        $out = [];
        foreach ($staged as $s) {
            if (! str_starts_with($s['path'], "tenants/{$tenantId}/mail-staging/") || str_contains($s['path'], '..')) {
                throw new \RuntimeException('Staged attachment does not belong to this tenant.');
            }
            $out[] = new EmailAttachmentDTO($s['filename'], $s['mime'], (string) Storage::disk($this->disk())->get($s['path']));
        }

        return $out;
    }

    /** @param list<array{path:string,filename:string,mime:string}> $staged */
    public function purge(string $tenantId, array $staged): void
    {
        foreach ($staged as $s) {
            if (str_starts_with($s['path'], "tenants/{$tenantId}/mail-staging/") && ! str_contains($s['path'], '..')) {
                Storage::disk($this->disk())->delete($s['path']);
            }
        }
    }

    private function disk(): string
    {
        return (string) config('tenancy.private_disk', 'local');
    }
}
