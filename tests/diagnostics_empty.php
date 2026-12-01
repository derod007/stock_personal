<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/diagnostics-empty-'.bin2hex(random_bytes(6));
$previous=getenv('PAPER_STATE_DIR');
putenv('PAPER_STATE_DIR='.$dir);
$_GET=['account'=>'paper-kr-recovery-v2','mode'=>'forward'];
set_error_handler(static function(int $severity,string $message,string $file,int $line):never {
    throw new ErrorException($message,0,$severity,$file,$line);
});
ob_start();
try {
    require __DIR__.'/../paper_diagnostics.php';
    $html=ob_get_contents();
    if(!str_contains($html,'아직 계좌 기록이 없습니다.')||!str_contains($html,'실행 로그가 없습니다.'))
        throw new RuntimeException('Missing empty-account explanation');
    if(file_exists($dir))throw new RuntimeException('Read created operational directory');
} finally {
    ob_end_clean(); restore_error_handler();
    putenv($previous===false?'PAPER_STATE_DIR':'PAPER_STATE_DIR='.$previous);
}
echo "PASS empty account renders without warnings or writes\n";
