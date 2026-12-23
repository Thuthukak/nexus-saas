<?php

declare(strict_types=1);

namespace Modules\Core\Email;

use App\Kernel\Contracts\EmailSender;
use App\Kernel\Dtos\OutboundEmailDTO;

/** REPLACES the overlay-10 file: validates attachments and parks their bytes on disk instead of in the job. */
final class EmailGateway implements EmailSender
{
    public function __construct(private readonly StagedAttachments $staging)
    {
    }

    public function send(OutboundEmailDTO $email): void
    {
        OutboundEmailValidator::validate($email);

        $staged = $this->staging->stage($email->tenantId, $email->attachments);
        SendTenantEmail::dispatch($email->withAttachments([]), $staged);
    }
}
