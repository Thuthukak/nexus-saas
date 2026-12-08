<?php

declare(strict_types=1);

namespace App\Platform\Domains\Certificates;

interface CertificateIssuer
{
    /** Make sure a working certificate exists for this hostname. False = not ready yet (retried later). Never throws. */
    public function ensureCertificate(string $hostname): bool;
}
