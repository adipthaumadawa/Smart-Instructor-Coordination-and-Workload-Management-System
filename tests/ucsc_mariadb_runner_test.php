<?php
declare(strict_types=1);
require_once __DIR__.'/../scripts/ucsc_mariadb_repository_test.php';

$tests=[];
$tests['accept exact escaped disposable grant with required privileges including INDEX'] = static function (): void {
    validateGrantLines([
        'GRANT USAGE ON *.* TO `ucsc_test`@`localhost` IDENTIFIED BY PASSWORD \'*0123456789012345678901234567890123456789\'',
        'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, REFERENCES, INDEX, CREATE VIEW, SHOW VIEW ON `ucsc\\_workload\\_disposable\\_42`.* TO `ucsc_test`@`localhost`',
    ]);
};
$tests['accept escaped grant without authentication suffix'] = static function (): void {
    validateGrantLines([
        'GRANT USAGE ON *.* TO `ucsc_test`@`localhost`',
        'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, REFERENCES, INDEX, CREATE VIEW, SHOW VIEW ON `ucsc\\_workload\\_disposable\\_42`.* TO `ucsc_test`@`localhost`',
    ]);
};
$tests['reject database grant missing INDEX'] = static function (): void {
    rejectGrant([globalGrant(), databaseGrant(str_replace(', INDEX','',privileges()))]);
};
$tests['reject unexpected database privilege'] = static function (): void {
    rejectGrant([globalGrant(),databaseGrant(privileges().', FILE')]);
};
$tests['reject unescaped underscore schema identifier'] = static function (): void {
    rejectGrant([globalGrant(),'GRANT '.privileges().' ON `ucsc_workload_integration_patch`.* TO `ucsc_test`@`localhost`']);
};
$tests['reject wildcard database scope'] = static function (): void {
    rejectGrant([globalGrant(),'GRANT '.privileges().' ON `ucsc\\_workload\\_disposable\\_%`.* TO `ucsc_test`@`localhost`']);
};
$tests['reject additional database scope'] = static function (): void {
    rejectGrant([globalGrant(),databaseGrant(privileges()),'GRANT SELECT ON `other\\_database`.* TO `ucsc_test`@`localhost`']);
};
$tests['reject unexpected global privilege'] = static function (): void {
    rejectGrant(['GRANT SELECT ON *.* TO `ucsc_test`@`localhost`',databaseGrant(privileges())]);
};
$tests['reject grant option'] = static function (): void {
    rejectGrant([globalGrant(),databaseGrant(privileges()).' WITH GRANT OPTION']);
};
$tests['reject granted role'] = static function (): void {
    rejectGrant([globalGrant(),databaseGrant(privileges()),'GRANT `some_role`@`%` TO `ucsc_test`@`localhost`']);
};
$tests['reject duplicate scope'] = static function (): void {
    rejectGrant([globalGrant(),databaseGrant(privileges()),databaseGrant(privileges())]);
};
$tests['positional query parameters bind one-based'] = static function (): void {
    $pdo=new BindingCapturePdo(); queryRows($pdo,'SELECT ?, ?',[TARGET_DB,42]);
    checkRunner(array_keys($pdo->statement->bindings)===[1,2] && array_column($pdo->statement->bindings,0)===[TARGET_DB,42],'positional binding must start at one');
};
$tests['named query parameters remain unchanged'] = static function (): void {
    $pdo=new BindingCapturePdo(); queryRows($pdo,'SELECT :db, :revision',[':db'=>TARGET_DB,':revision'=>2]);
    checkRunner(array_keys($pdo->statement->bindings)==[':db',':revision'],'named parameter names must remain unchanged');
};

function privileges(): string { return 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, REFERENCES, INDEX, CREATE VIEW, SHOW VIEW'; }
function globalGrant(): string { return 'GRANT USAGE ON *.* TO `ucsc_test`@`localhost`'; }
function databaseGrant(string $privileges): string { return 'GRANT '.$privileges.' ON `ucsc\\_workload\\_disposable\\_42`.* TO `ucsc_test`@`localhost`'; }
function rejectGrant(array $lines): void { try { validateGrantLines($lines); } catch (RuntimeException $e) { return; } throw new RuntimeException('Expected rejected grant example.'); }
function checkRunner(bool $condition,string $message): void { if (!$condition) throw new RuntimeException($message); }
final class BindingCapturePdo extends PDO {
    public BindingCaptureStatement $statement;
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false { $this->statement=new BindingCaptureStatement(); return $this->statement; }
}
final class BindingCaptureStatement extends PDOStatement {
    public array $bindings=[];
    public function __construct() {}
    public function bindValue(string|int $param,mixed $value,int $type=PDO::PARAM_STR): bool { $this->bindings[$param]=[$value,$type]; return true; }
    public function execute(?array $params=null): bool { return true; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array { return []; }
}
$passed=0;$failed=[];foreach($tests as $name=>$test){try{$test();$passed++;}catch(Throwable $e){$failed[]=['test'=>$name,'error'=>$e->getMessage()];}}
echo 'MariaDB runner unit tests: '.count($tests).'; Passed: '.$passed.'; Failed: '.count($failed).'; Skipped: 0'.PHP_EOL;
foreach($failed as $failure) echo 'FAIL '.$failure['test'].': '.$failure['error'].PHP_EOL;
exit($failed?1:0);
