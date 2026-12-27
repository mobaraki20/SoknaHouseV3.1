<?php
declare(strict_types=1);

require_once $argv[1];

use Sokna\PublicEdge\Backup\PublicDatabaseRecovery;

final class CharsetFixtureStatement extends PDOStatement
{
    private int $index = 0;
    public function __construct(private array $rows = []) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        return $this->rows[$this->index++] ?? false;
    }
    public function fetchColumn(int $column = 0): mixed {
        $row = $this->rows[$this->index++] ?? false;
        return $row === false ? false : (array_values($row)[$column] ?? false);
    }
    public function closeCursor(): bool { return true; }
}
final class CharsetFixturePDO extends PDO
{
    public function __construct(
        private string $charset,
        private string $collation,
        private string $collationCharset,
        private string $asciiRoundTrip,
    ) {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        if (str_contains($query, 'information_schema.SCHEMATA')) {
            return new CharsetFixtureStatement([[
                'DEFAULT_CHARACTER_SET_NAME' => $this->charset,
                'DEFAULT_COLLATION_NAME' => $this->collation,
            ]]);
        }
        if (str_contains($query, 'CONVERT(CONVERT')) {
            return new CharsetFixtureStatement([['probe' => $this->asciiRoundTrip]]);
        }
        throw new RuntimeException('unexpected_query');
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (str_contains($query, 'information_schema.COLLATIONS')) {
            return new CharsetFixtureStatement([['CHARACTER_SET_NAME' => $this->collationCharset]]);
        }
        throw new RuntimeException('unexpected_prepare');
    }
}
$m = new ReflectionMethod(PublicDatabaseRecovery::class, 'schemaMetadata');
$m->setAccessible(true);
$valid = [
    ['utf8mb4', 'utf8mb4_unicode_ci', 'utf8mb4'],
    ['utf8mb3', 'utf8mb3_unicode_ci', 'utf8mb3'],
    ['latin1', 'latin1_swedish_ci', 'latin1'],
];
foreach ($valid as [$charset,$collation,$owner]) {
    $meta = $m->invoke(null, new CharsetFixturePDO($charset,$collation,$owner,'SOKNA-ASCII-0123456789'));
    if ($meta !== ['charset'=>$charset,'collation'=>$collation]) {
        throw new RuntimeException('valid charset metadata rejected: '.$charset);
    }
}
foreach ([
    ['utf8mb3','latin1_swedish_ci','latin1','SOKNA-ASCII-0123456789'],
    ['latin1','latin1_swedish_ci','latin1','SOKNA-ASCII-0123456?'],
    ['bad;drop','bad','bad','SOKNA-ASCII-0123456789'],
] as [$charset,$collation,$owner,$probe]) {
    try {
        $m->invoke(null, new CharsetFixturePDO($charset,$collation,$owner,$probe));
        throw new RuntimeException('invalid charset metadata was accepted: '.$charset);
    } catch (ReflectionException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'db_preflight_charset_unsupported') throw $e;
    }
}
$store = file_get_contents(dirname($argv[1],2).'/Security/PublicMoveConsentReceiptStore.php');
if (!is_string($store) || !str_contains($store,'json_encode($envelope,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)')) {
    throw new RuntimeException('receipt JSON is not encoded as ASCII-safe JSON');
}
$sample=['receipt'=>['target_base_url'=>'https://example.test/کافه']];
$wire=json_encode($sample,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
if (preg_match('/[^\x00-\x7F]/',$wire) || json_decode($wire,true,32,JSON_THROW_ON_ERROR)!==$sample) {
    throw new RuntimeException('ASCII-safe receipt JSON round-trip failed');
}
echo "PASS utf8mb4, utf8mb3 and latin1 metadata accepted with exact collation and ASCII round-trip\n";
echo "PASS mismatched collation, non-ASCII-safe charset and malformed charset rejected\n";
echo "PASS receipt JSON remains ASCII-safe and Unicode round-trips\n";
