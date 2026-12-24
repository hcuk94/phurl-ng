<?php
declare(strict_types=1);

namespace Phurl\Analytics;

/**
 * A local, best-effort fixed-second budget shared by workers in one instance.
 * It stores at most one short counter, not identities or queued click events.
 */
final class ClickBudget
{
    public static function limit(string|false $configured): int {
        if ($configured === false || $configured === '') { return 100; }
        if (!preg_match('/^(?:0|[1-9][0-9]{0,3})$/D', $configured)) { return 0; }
        $limit=(int)$configured;
        return $limit<=1000 ? $limit : 0;
    }

    public static function admit(string $directory, int $limit, ?int $second=null): bool {
        if ($limit<1 || $limit>1000) { return false; }
        $second ??= time();
        if ($second<0) { return false; }
        if (!is_dir($directory) && !@mkdir($directory,0700) && !is_dir($directory)) { return false; }
        // Avoid accepting files in another user's writable directory or a symlink.
        clearstatcache(true,$directory);
        $mode=@fileperms($directory);
        if (is_link($directory) || $mode===false || ($mode&0777)!==0700 || !is_writable($directory)) { return false; }
        $path=$directory.'/budget';
        if (is_link($path) || (file_exists($path) && !is_file($path))) { return false; }
        $file=@fopen($path,'c+b');
        if ($file===false) { return false; }
        try {
            $stat=fstat($file);
            if ($stat===false || ($stat['mode']&0170000)!==0100000 || $stat['nlink']!==1) { return false; }
            // A few short nonblocking attempts let ordinary concurrent workers
            // share the counter; never queue behind a stalled worker.
            $locked=false;
            for ($attempt=0;$attempt<10;$attempt++) {
                if (flock($file,LOCK_EX|LOCK_NB)) { $locked=true; break; }
                usleep(1000);
            }
            if (!$locked) { return false; }
            $raw=stream_get_contents($file,64);
            if ($raw===false) { return false; }
            $used=0;
            if ($raw!=='') {
                if (!preg_match('/^([0-9]{1,12}):([0-9]{1,4})\n$/D',$raw,$match) || !feof($file)) { return false; }
                $previous=(int)$match[1];
                if ($second<$previous) { return false; } // Clock moved backwards.
                if ($second===$previous) { $used=(int)$match[2]; }
            }
            if ($used >= $limit) { return false; }
            $next=$second.':'.($used+1)."\n";
            if (!rewind($file) || !ftruncate($file,0) || fwrite($file,$next)!==strlen($next) || !fflush($file)) { return false; }
            return true;
        } finally {
            fclose($file);
        }
    }
}
