<?php
declare(strict_types=1);
namespace ChartEntryLab;

/** Accept only volume corrections; immutable decisions keep their original input hashes. */
final class PaperVolumeRevision
{
    public static function eligible(array $state): bool
    {
        return ($state['mode']??null)==='forward' && ($state['config']['id']??null)==='paper-kr-recovery-v2'
            && ($state['config']['currency']??null)==='KRW' && empty($state['halted']);
    }

    /** Inspect before rolling-window merge can hide missing or duplicate historical rows. */
    public static function inputIssues(array $state,array $incoming): array
    {
        $horizons=[];$issues=[];
        foreach($state['frozen'] as $key=>$frozen){[$symbol,$date]=explode(':',$key,2);$horizons[$symbol]=max($horizons[$symbol]??0,(int)$date);}
        foreach($incoming as $symbol=>$bars) {
            if(!isset($horizons[$symbol]))continue;
            $seen=[];
            foreach($bars as $bar){$at=$bar['available_at'];if(isset($seen[$at]))$issues[]=['symbol'=>$symbol,'session'=>$at,'kind'=>'duplicate'];$seen[$at]=true;}
            $start=$seen?min(array_keys($seen)):0;
            foreach($state['history'][$symbol]??[] as $bar) {
                $at=$bar['available_at'];
                // A provider's shorter rolling prefix is retained from history, as before.
                if($at>=$start && $at<=$horizons[$symbol] && !isset($seen[$at]))$issues[]=['symbol'=>$symbol,'session'=>$at,'kind'=>'missing'];
            }
        }
        return $issues;
    }

    public static function volumeOnly(array $before,array $after): bool
    {
        if(!$before || count($before)!==count($after))return false;
        $changed=false;
        foreach($before as $i=>$old) {
            $new=$after[$i];
            if(PaperJournal::encode($old)===PaperJournal::encode($new))continue;
            foreach([$old,$new] as $bar) {
                $volume=$bar['volume']??null;
                if((!is_int($volume)&&!is_float($volume)) || !is_finite((float)$volume) || $volume<0)return false;
            }
            if(PaperJournal::encode($old['volume'])===PaperJournal::encode($new['volume']))return false;
            unset($old['volume'],$new['volume']);
            if(PaperJournal::encode($old)!==PaperJournal::encode($new))return false;
            $changed=true;
        }
        return $changed;
    }
}
