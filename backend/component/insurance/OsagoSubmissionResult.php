<?php

namespace backend\component\insurance;

use common\models\Police;

/**
 * Outcome of OsagoSubmissionService::submit(): which path was taken and
 * whatever the caller needs to report it (Gross: the queue push's return
 * value, for the same admin-audit log BotController always sent; EAI: the
 * saved Police record + payment link; failure: nothing beyond the mode).
 */
class OsagoSubmissionResult
{
    private function __construct(
        public readonly string $mode,
        public readonly ?Police $police = null,
        public readonly ?string $paymentLink = null,
        public readonly mixed $grossJobId = null
    ) {
    }

    public static function gross(mixed $jobId): self
    {
        return new self('gross', null, null, $jobId);
    }

    /** Uzbekinvest navbatiga qo'yildi — natija ham Gross kabi keyinroq, worker tugagach yuboriladi. */
    public static function uzbekinvest(mixed $jobId): self
    {
        return new self('uzbekinvest', null, null, $jobId);
    }

    /** EAI akkaunt navbatiga qo'yildi — natija (yoki boshqa provayderga fallback) keyinroq, worker tugagach. */
    public static function eai(mixed $jobId): self
    {
        return new self('eai', null, null, $jobId);
    }

    public static function failed(): self
    {
        return new self('failed');
    }
}
