<?php
declare(strict_types=1);
namespace ChartEntryLab;

/** Dated sector membership plus market-wide turnover. CLI only. */
final class LeaderIndustryFeed
{
    private const GROUPS = [
        '1010','1510','2010','2020','2030','2510','2520','2530','2550','2560',
        '3010','3020','3030','3510','3520','4010','4020','4030','4040','4050',
        '4510','4520','4530','4535','4540','5010','5020','5510'
    ];
    private const NAVER='https://polling.finance.naver.com/api/realtime/domestic/';
    private const KRX='https://data-dbg.krx.co.kr/svc/apis/';

    public function __construct(private readonly ?\Closure $transport=null) {}

    private function get(string $url,array $headers=[]): array
    {
        if ($this->transport) return ($this->transport)($url,$headers);
        for ($try=0;$try<3;$try++) {
            usleep(350000+1000000*$try);
            $ch=curl_init($url);
            curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_ENCODING=>'',
                CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_USERAGENT=>'Mozilla/5.0',
                CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json'],$headers)]);
            if (PHP_OS_FAMILY==='Windows' && defined('CURLSSLOPT_NATIVE_CA')
                && str_starts_with($url,'https://www.wiseindex.com/')) {
                curl_setopt($ch,CURLOPT_SSL_OPTIONS,CURLSSLOPT_NATIVE_CA);
            }
            $body=curl_exec($ch);
            $status=curl_getinfo($ch,CURLINFO_HTTP_CODE);
            if ($status===200 && $body) return json_decode($body,true,512,JSON_THROW_ON_ERROR);
            if ($status>=400 && $status<500) break;
        }
        throw new \RuntimeException('Industry provider HTTP '.$status);
    }

    public static function group(array $data,string $id,string $day): array
    {
        $rows=$data['list']??[];
        if (!preg_match('~^/Date\(([0-9]{13})\)/$~D',$data['info']['TRD_DT']??'',$m)
            || gmdate('Y-m-d',intdiv((int)$m[1],1000)+32400)!==$day
            || !$rows || count($rows)!==($data['info']['CNT']??0)) {
            throw new \RuntimeException('Undated industry group');
        }
        $seen=[];
        foreach ($rows as $r) {
            $code=$r['CMP_CD']??'';
            if (($r['IDX_CD']??'')!=='G'.$id || !preg_match('/^[0-9][0-9A-Z]{5}$/D',$code)
                || isset($seen[$code])) throw new \RuntimeException('Invalid industry member');
            $seen[$code]=true;
        }
        return ['name'=>preg_replace('/^WICS\s+/u','',$rows[0]['IDX_NM_KOR']),
            'codes'=>array_map('strval',array_keys($seen))];
    }

    private static function price(string $market,mixed $close,mixed $volume,mixed $amount,mixed $change): ?array
    {
        if (!is_numeric($volume) || $volume<0) throw new \RuntimeException('Invalid volume');
        if ($volume==0 || (is_numeric($amount) && $amount==0)) return null;
        if (!is_numeric($amount) || $amount<0 || !is_numeric($change) || !is_numeric($close) || $close<=0)
            throw new \RuntimeException('Invalid close');
        return ['market'=>$market,'amount'=>(int)$amount,'change'=>(float)$change];
    }

    private function official(string $date,string $key): ?array
    {
        $prices=$indices=[];
        foreach (['KS'=>['stk','kospi','코스피'],'KQ'=>['ksq','kosdaq','코스닥']] as $market=>[$id,$index,$name]) {
            $headers=['AUTH_KEY: '.$key];
            $rows=$this->get(self::KRX.'sto/'.$id.'_bydd_trd?basDd='.$date,$headers)['OutBlock_1']??[];
            if (count($rows)<500) return null;
            foreach ($rows as $r) {
                $code=$r['ISU_CD']??'';
                if (($r['BAS_DD']??'')!==$date || ($r['MKT_NM']??'')!==strtoupper($index)
                    || !$code || array_key_exists($code,$prices)) return null;
                $prices[$code]=self::price($market,$r['TDD_CLSPRC'],$r['ACC_TRDVOL'],$r['ACC_TRDVAL'],$r['FLUC_RT']);
            }
            $items=$this->get(self::KRX.'idx/'.$index.'_dd_trd?basDd='.$date,$headers)['OutBlock_1']??[];
            foreach ($items as $r) {
                if (($r['IDX_NM']??'')!==$name) continue;
                if (($r['BAS_DD']??'')!==$date || !is_numeric($r['FLUC_RT']??null) || isset($indices[$market])) return null;
                $indices[$market]=(float)$r['FLUC_RT'];
            }
            if (!isset($indices[$market])) return null;
        }
        return compact('prices','indices')+['provider'=>'KRX'];
    }

    private function evening(string $day,array $codes): array
    {
        $prices=$indices=[];
        $headers=['Referer: https://finance.naver.com/'];
        foreach (array_chunk($codes,40) as $batch) {
            try {
                $rows=$this->get(self::NAVER.'stock/'.implode(',',$batch),$headers)['datas']??[];
            } catch (\Throwable) { continue; }
            foreach ($rows as $r) {
                $code=$r['itemCode']??'';
                $market=$r['stockExchangeType']['code']??'';
                if (!in_array($code,$batch,true) || array_key_exists($code,$prices)
                    || !in_array($market,['KS','KQ'],true)) throw new \RuntimeException('Unmatched stock');
                if (!LeaderMarket::regularClose($day,$r)) continue;
                if (($r['tradeStopType']['name']??'')==='HALTED'
                    && ($r['accumulatedTradingVolumeRaw']??null)===''
                    && ($r['accumulatedTradingValueRaw']??null)==='') {
                    $prices[$code]=null;
                    continue;
                }
                // A positive volume and high bound a missing small turnover.
                // The bound can prove a lower rank but is not a turnover quote.
                if (($r['accumulatedTradingValueRaw']??null)===''
                    && is_numeric($r['accumulatedTradingVolumeRaw']??null) && $r['accumulatedTradingVolumeRaw']>0
                    && is_numeric($r['highPriceRaw']??null) && $r['highPriceRaw']>0
                    && is_numeric($r['closePriceRaw']??null) && $r['closePriceRaw']>0
                    && $r['closePriceRaw']<=$r['highPriceRaw'] && is_numeric($r['fluctuationsRatioRaw']??null)) {
                    $prices[$code]=['market'=>$market,'amount'=>null,'change'=>(float)$r['fluctuationsRatioRaw'],
                        'maxAmount'=>$r['highPriceRaw']*$r['accumulatedTradingVolumeRaw']];
                    continue;
                }
                try {
                    $prices[$code]=self::price($market,$r['closePriceRaw']??null,$r['accumulatedTradingVolumeRaw']??null,
                        $r['accumulatedTradingValueRaw']??null,$r['fluctuationsRatioRaw']??null);
                } catch (\RuntimeException) { continue; }
            }
        }
        try {
            $rows=$this->get(self::NAVER.'index/KOSPI,KOSDAQ',$headers)['datas']??[];
        } catch (\Throwable) { $rows=[]; }
        foreach ($rows as $r) {
            $market=['KOSPI'=>'KS','KOSDAQ'=>'KQ'][$r['itemCode']??'']??null;
            if ($market && ($r['stockExchangeType']['code']??null)===$market && !isset($indices[$market])
                && substr($r['localTradedAt']??'',0,10)===$day && ($r['marketStatus']??'')==='CLOSE'
                && is_numeric($r['fluctuationsRatioRaw']??null)) $indices[$market]=(float)$r['fluctuationsRatioRaw'];
        }
        return compact('prices','indices')+['provider'=>'Naver'];
    }

    public function collect(string $day,array $rows): array
    {
        $codes=array_map(static fn($s)=>substr($s,0,6),array_keys($rows));
        $date=str_replace('-','',$day);
        $groups=$failed=[];
        $received=false;
        foreach (self::GROUPS as $id) {
            try {
                $data=$this->get('https://www.wiseindex.com/Index/GetIndexComponets?ceil_yn=0&dt='.$date.'&sec_cd=G'.$id);
                $received=true;
                $group=self::group($data,$id,$day);
                if (array_intersect($codes,$group['codes'])) $groups[$id]=$group;
            } catch (\Throwable) {
                $failed[]=$id;
                // Stop a repeated connection outage before it consumes the whole job.
                // A dated but invalid group remains a normal per-group failure.
                if (!$received && count($failed)===3) {
                    throw new \RuntimeException('Industry groups unavailable');
                }
            }
        }
        $file=dirname(__DIR__).'/data/raw/research/historical-amount-top100-202510/.krx-auth-key';
        $key=$this->transport?'fixture':trim(getenv('KRX_AUTH_KEY') ?: getenv('KRX_API_KEY') ?:
            (is_file($file)?file_get_contents($file):''));
        try { $batch=$key!==''?$this->official($date,$key):null; }
        catch (\Throwable) { $batch=null; }
        if (!$batch) {
            foreach ($groups as $g) $codes=array_merge($codes,$g['codes']);
            $batch=$this->evening($day,array_values(array_unique($codes)));
        }
        return $batch+compact('groups','failed');
    }
}
