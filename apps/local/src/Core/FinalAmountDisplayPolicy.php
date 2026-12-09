<?php
declare(strict_types=1);

namespace Sokna\Local\Core;

use PDO;
use RuntimeException;

/**
 * Read the installation-wide display policy at the point the snapshot is made.
 * Stored amounts remain integer toman; this flag affects only final UI amounts.
 * Never replace a missing/invalid database response with a browser preference.
 */
final class FinalAmountDisplayPolicy
{
    public static function enabled(PDO $pdo): bool
    {
        $query=$pdo->query("SELECT setting_value FROM settings WHERE setting_key='payment.final_amount_rial' LIMIT 1");
        if ($query === false) throw new RuntimeException('Unable to read the final-amount currency policy.');
        $raw=$query->fetchColumn();
        $query->closeCursor();
        // Old installations without this optional key retain the documented default.
        if ($raw === false) return false;
        $value=strtolower(trim((string)$raw));
        if (in_array($value,['1','true','yes','on'],true)) return true;
        if (in_array($value,['0','false','no','off',''],true)) return false;
        // Corruption must not silently turn an IRR display into IRT at the POS.
        throw new RuntimeException('Invalid final-amount currency policy in settings.');
    }
}
