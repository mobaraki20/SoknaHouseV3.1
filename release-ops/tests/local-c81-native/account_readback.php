<?php
declare(strict_types=1);

use Sokna\Local\Domain\Finance\SettlementStateConflict;

/** Preserve the real product's rejection of closed accounts, not a fabricated zero balance. */
function readSettlementAccount(callable $read, array $session): array
{
    try {
        $account = $read();
        if (!in_array($session['status'], ['active', 'pending'], true)) {
            throw new RuntimeException('QA_UNEXPECTED_ACCOUNT_FOR_NONOPEN_SESSION');
        }
        return ['account' => $account, 'account_state' => 'open'];
    } catch (SettlementStateConflict $e) {
        if ($session['status'] !== 'closed' || $e->errorCode !== 'session_closed' || $e->httpStatus !== 409) {
            throw $e;
        }
        return ['account' => null, 'account_state' => 'closed_session_409'];
    }
}
