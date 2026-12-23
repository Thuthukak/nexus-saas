<?php

use App\Kernel\Dtos\EmailAttachmentDTO;
use App\Kernel\Dtos\OutboundEmailDTO;
use Modules\Core\Email\AttachmentRules;
use Modules\Core\Email\OutboundEmailValidator;

function att(string $name = 'INV-1.pdf', string $mime = 'application/pdf', string $bytes = "%PDF-1.4\nbody"): EmailAttachmentDTO
{
    return new EmailAttachmentDTO($name, $mime, $bytes);
}

function mailWith(array $attachments): OutboundEmailDTO
{
    return new OutboundEmailDTO('0b9f6c34-5a1e-4d52-9a57-3f6a1c2d8e90', 'to@example.com', 'Hello', 'Body', attachments: $attachments);
}

it('accepts a real-looking pdf, png, jpeg, csv and text file', function () {
    expect(AttachmentRules::validate([
        att(), att('a.png', 'image/png', "\x89PNG\r\n\x1a\nxx"), att('b.JPG', 'image/jpeg', "\xFF\xD8\xFF\xE0xx"),
        att('c.csv', 'text/csv', "a,b\n1,2"), att('d.txt', 'text/plain', 'hi'),
    ]))->toBeNull();
});

it('rejects unsafe or mismatched attachments', function (array $files) {
    expect(fn () => AttachmentRules::validate($files))->toThrow(InvalidArgumentException::class);
})->with([
    'executable' => [[att('run.exe', 'application/x-msdownload', 'MZxx')]],
    'script' => [[att('x.php', 'text/plain', '<?php')]],
    'double extension' => [[att('invoice.pdf.exe', 'application/pdf', '%PDF-')]],
    'wrong mime for extension' => [[att('a.pdf', 'image/png', '%PDF-1')]],
    'exe renamed to pdf' => [[att('a.pdf', 'application/pdf', 'MZ\x90\x00')]],
    'empty' => [[att('a.pdf', 'application/pdf', '')]],
    'path in name' => [[att('../a.pdf')]],
    'backslash in name' => [[att('x\\a.pdf')]],
    'newline in name' => [[att("a\r\nBcc: x.pdf")]],
    'hidden file' => [[att('.pdf')]],
    'no extension' => [[att('invoice', 'application/pdf')]],
    'too long a name' => [[att(str_repeat('a', 150).'.pdf')]],
]);

it('limits the number of files and the total size', function () {
    expect(fn () => AttachmentRules::validate(array_fill(0, 6, att())))->toThrow(InvalidArgumentException::class);
    expect(fn () => AttachmentRules::validate([att('a.txt', 'text/plain', str_repeat('x', 2_000_000)), att('b.txt', 'text/plain', str_repeat('x', 1_000_001))]))->toThrow(InvalidArgumentException::class);
    expect(AttachmentRules::validate([att('a.txt', 'text/plain', str_repeat('x', 3_000_000))]))->toBeNull();
});

it('validates attachments as part of the outbound email', function () {
    expect(OutboundEmailValidator::validate(mailWith([att()])))->toBeNull();
    expect(fn () => OutboundEmailValidator::validate(mailWith([att('x.exe', 'application/x-msdownload', 'MZ')])))->toThrow(InvalidArgumentException::class);
});

it('keeps old callers working: attachments default to none, and withAttachments copies everything else', function () {
    $m = new OutboundEmailDTO('t', 'a@b.example', 'S', 'B', replyRecordType: 'ticket', replyRecordId: '7');
    $c = $m->withAttachments([att()]);

    expect($m->attachments)->toBe([])->and($c->attachments)->toHaveCount(1)
        ->and($c->replyRecordType)->toBe('ticket')->and($c->replyRecordId)->toBe('7')->and($c->subject)->toBe('S')->and($c->tenantId)->toBe('t');
});
