<?php

use App\Kernel\Contracts\EmailSender;
use App\Kernel\Dtos\EmailAttachmentDTO;
use App\Kernel\Dtos\OutboundEmailDTO;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Email\EmailComposer;
use Modules\Core\Email\SendTenantEmail;
use Modules\Core\Email\StagedAttachments;
use Tests\TestCase;

require_once __DIR__.'/CoreTestHelpers.php';
require_once __DIR__.'/CoreHttpHelpers.php';

uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    Mail::fake();
    Storage::fake('local');
    config(['tenancy.private_disk' => 'local']);
    [$this->idA] = coreHttpTenant('alpha');
    $this->dto = fn (array $files) => new OutboundEmailDTO($this->idA, 'to@example.com', 'Invoice', 'Body', attachments: $files);
    $this->pdf = new EmailAttachmentDTO('INV-000001.pdf', 'application/pdf', "%PDF-1.4\nHello");
});

it('queues the email without the bytes and parks the file under the tenant\'s own folder', function () {
    Queue::fake();
    app(EmailSender::class)->send(($this->dto)([$this->pdf]));

    Queue::assertPushed(SendTenantEmail::class, function (SendTenantEmail $job) {
        $s = $job->staged[0];

        return $job->email->attachments === [] && count($job->staged) === 1 && str_starts_with($s['path'], "tenants/{$this->idA}/mail-staging/")
            && Storage::disk('local')->get($s['path']) === "%PDF-1.4\nHello" && $s['filename'] === 'INV-000001.pdf';
    });
});

it('refuses a bad attachment before anything is queued or stored', function () {
    Queue::fake();
    $bad = new EmailAttachmentDTO('run.exe', 'application/x-msdownload', 'MZ');

    expect(fn () => app(EmailSender::class)->send(($this->dto)([$bad])))->toThrow(InvalidArgumentException::class);
    Queue::assertNothingPushed();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('loads staged files back and purges them', function () {
    $svc = app(StagedAttachments::class);
    $staged = $svc->stage($this->idA, [$this->pdf]);

    $loaded = $svc->load($this->idA, $staged);
    expect($loaded[0]->contents)->toBe($this->pdf->contents)->and($loaded[0]->filename)->toBe('INV-000001.pdf');

    $svc->purge($this->idA, $staged);
    expect(Storage::disk('local')->exists($staged[0]['path']))->toBeFalse();
});

it('will not load or delete a file outside the tenant\'s staging folder', function () {
    $svc = app(StagedAttachments::class);
    Storage::disk('local')->put('tenants/other/secret.txt', 'secret');
    $evil = [['path' => 'tenants/other/secret.txt', 'filename' => 'a.txt', 'mime' => 'text/plain'],
        ['path' => "tenants/{$this->idA}/mail-staging/../../other/secret.txt", 'filename' => 'a.txt', 'mime' => 'text/plain']];

    expect(fn () => $svc->load($this->idA, [$evil[0]]))->toThrow(RuntimeException::class)
        ->and(fn () => $svc->load($this->idA, [$evil[1]]))->toThrow(RuntimeException::class);
    $svc->purge($this->idA, $evil);
    expect(Storage::disk('local')->exists('tenants/other/secret.txt'))->toBeTrue();
});

it('attaches the files to the composed message', function () {
    $m = EmailComposer::compose(($this->dto)([$this->pdf]), ['address' => 'from@p.test', 'name' => 'Acme', 'reply_to' => null]);

    expect($m->getAttachments())->toHaveCount(1)
        ->and($m->getAttachments()[0]->getFilename())->toBe('INV-000001.pdf')
        ->and($m->getAttachments()[0]->getMediaType().'/'.$m->getAttachments()[0]->getMediaSubtype())->toBe('application/pdf')
        ->and($m->getAttachments()[0]->getBody())->toBe($this->pdf->contents);
});

it('sends attachments to Microsoft Graph as base64 file attachments', function () {
    \Illuminate\Support\Facades\Http::fake(['graph.microsoft.com/*' => \Illuminate\Support\Facades\Http::response('', 202)]);
    $m = EmailComposer::compose(($this->dto)([$this->pdf]), ['address' => 'from@acme.example', 'name' => 'Acme', 'reply_to' => null]);

    app(\Modules\Core\Email\MicrosoftGraphClient::class)->sendMail('token', $m);

    \Illuminate\Support\Facades\Http::assertSent(function ($req) {
        $a = $req['message']['attachments'][0] ?? null;

        return $a !== null && $a['name'] === 'INV-000001.pdf' && $a['contentType'] === 'application/pdf'
            && $a['@odata.type'] === '#microsoft.graph.fileAttachment' && base64_decode($a['contentBytes']) === $this->pdf->contents;
    });
});

it('leaves mail without attachments exactly as before', function () {
    $m = EmailComposer::compose(($this->dto)([]), ['address' => 'from@p.test', 'name' => 'Acme', 'reply_to' => null]);
    Queue::fake();
    app(EmailSender::class)->send(($this->dto)([]));

    expect($m->getAttachments())->toBe([]);
    Queue::assertPushed(SendTenantEmail::class, fn ($j) => $j->staged === []);
});
