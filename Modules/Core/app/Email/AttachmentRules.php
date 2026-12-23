<?php

declare(strict_types=1);

namespace Modules\Core\Email;

use App\Kernel\Dtos\EmailAttachmentDTO;
use InvalidArgumentException;

/**
 * Pure checks for outbound attachments. Allow-list only: the extension must be known, the declared type must
 * match it, and the first bytes must look like that type, so an executable cannot be sent as "invoice.pdf".
 */
final class AttachmentRules
{
    public const MAX_FILES = 5;
    public const MAX_TOTAL_BYTES = 3_000_000;   // Microsoft Graph's inline sendMail ceiling is about 3 MB

    /** extension => [mime, magic prefix (or null for text types)] */
    private const TYPES = [
        'pdf' => ['application/pdf', '%PDF-'],
        'png' => ['image/png', "\x89PNG\r\n\x1a\n"],
        'jpg' => ['image/jpeg', "\xFF\xD8\xFF"],
        'jpeg' => ['image/jpeg', "\xFF\xD8\xFF"],
        'csv' => ['text/csv', null],
        'txt' => ['text/plain', null],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'PK'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'PK'],
    ];

    /** @param list<EmailAttachmentDTO> $files @throws InvalidArgumentException */
    public static function validate(array $files): void
    {
        if (count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException('Too many attachments (maximum '.self::MAX_FILES.').');
        }
        $total = 0;
        foreach ($files as $f) {
            if (! $f instanceof EmailAttachmentDTO) {
                throw new InvalidArgumentException('Attachments must be EmailAttachmentDTO objects.');
            }
            $name = $f->filename;
            if ($name === '' || mb_strlen($name) > 150 || preg_match('#[/\\\\\x00-\x1f\x7f"<>:|?*]#', $name) || str_starts_with($name, '.')) {
                throw new InvalidArgumentException('Attachment file name is not valid.');
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            [$mime, $magic] = self::TYPES[$ext] ?? throw new InvalidArgumentException("Attachment type .{$ext} is not allowed.");
            if (strtolower($f->mimeType) !== $mime) {
                throw new InvalidArgumentException('Attachment type does not match its file name.');
            }
            if ($f->contents === '') {
                throw new InvalidArgumentException('Attachment is empty.');
            }
            if ($magic !== null && ! str_starts_with($f->contents, $magic)) {
                throw new InvalidArgumentException('Attachment content does not match its type.');
            }
            $total += strlen($f->contents);
        }
        if ($total > self::MAX_TOTAL_BYTES) {
            throw new InvalidArgumentException('Attachments are too large (maximum 3 MB in total).');
        }
    }
}
