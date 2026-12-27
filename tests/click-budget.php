<?php
declare(strict_types=1);
require __DIR__.'/../includes/ClickBudget.php';
use Phurl\Analytics\ClickBudget;

function budget_expect(bool $condition,string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
$directory=sys_get_temp_dir().'/phurl-ng-budget-test-'.bin2hex(random_bytes(12));
try {
    foreach ([[false,100],['',100],['0',0],['1',1],['1000',1000],['1001',0],['-1',0],['1.5',0],[' 5',0]] as [$value,$expected]) {
        budget_expect(ClickBudget::limit($value)===$expected,'Limit parsing failed');
    }
    budget_expect(!ClickBudget::admit($directory,0,100),'Disabled budget admitted');
    budget_expect(!file_exists($directory),'Disabled budget created state');
    budget_expect(ClickBudget::admit($directory,2,100),'First click lost');
    budget_expect(ClickBudget::admit($directory,2,100),'Second click lost');
    budget_expect(!ClickBudget::admit($directory,2,100),'Exceeded budget');
    budget_expect(!ClickBudget::admit($directory,2,99),'Backward clock granted new budget');
    budget_expect(ClickBudget::admit($directory,2,101),'Next second was not replenished');
    $file=fopen($directory.'/budget','r+b');
    flock($file,LOCK_EX);
    $start=hrtime(true);
    budget_expect(!ClickBudget::admit($directory,2,101),'Busy lock admitted');
    budget_expect(hrtime(true)-$start<250000000,'Busy counter stalled');
    fclose($file);
    budget_expect(ClickBudget::admit($directory,2,101),'Second click after unlock lost');
    file_put_contents($directory.'/budget','corrupt');
    budget_expect(!ClickBudget::admit($directory,2,102),'Corrupt state admitted');
    budget_expect(filesize($directory.'/budget')<64,'Counter grew without bound');
    unlink($directory.'/budget');
    symlink('/dev/null',$directory.'/budget');
    budget_expect(!ClickBudget::admit($directory,2,103),'Symlink accepted');
} finally {
    if (file_exists($directory.'/budget') || is_link($directory.'/budget')) { unlink($directory.'/budget'); }
    if (is_dir($directory)) { rmdir($directory); }
}
echo "Local click budget: bounds, clock, lock contention and failure semantics passed.\n";
