<?php
declare(strict_types=1);

namespace ChartEntryLab;

use ChartEntryLab\Type1Scan\{Store, Tracker};

/** Isolated inputs for the leader tab. Never call the operational scanner. */
final class LeaderMarket
{
    public const LIMIT = 500;

    public function __construct(private readonly string $dir, private readonly ?\Closure $transport = null) {}

    private function get(string $url, array $headers): array
    {
        if ($this->transport) return ($this->transport)($url, $headers);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_ENCODING=>'', CURLOPT_TIMEOUT=>15,
            CURLOPT_USERAGENT=>'Mozilla/5.0', CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json'], $headers),
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (!$body || $status !== 200) throw new \RuntimeException('Leader quote HTTP '.$status);
        usleep(200000);
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function bar(array $values): ?array
    {
        $bar = array_combine(['open','high','low','close','volume'], $values);
        if (!Tracker::valid($bar) || $bar['volume'] <= 0) return null;
        return array_map(static fn($x)=>$x+0, $bar);
    }

    private static function rank(array $pool): array
    {
        usort($pool, static fn($a,$b)=>($b['won'] <=> $a['won']) ?: strcmp($a['symbol'],$b['symbol']));
        $leaders = [];
        foreach (array_slice($pool,0,self::LIMIT) as $i=>$item) {
            $leaders[$item['symbol']] = ['rank'=>$i+1,'name'=>$item['name'],'won'=>$item['won']];
        }
        if (count($leaders)!==self::LIMIT) throw new \RuntimeException('Incomplete TOP500');
        return $leaders;
    }

    public static function fromExchange(string $day, array $markets): array
    {
        $bars = $pool = $seen = [];
        foreach (['KOSPI'=>'KS','KOSDAQ'=>'KQ'] as $market=>$suffix) {
            if (count($markets[$market] ?? []) < self::LIMIT) throw new \RuntimeException('Incomplete KRX market');
            foreach ($markets[$market] as $r) {
                $code = $r['ISU_CD'] ?? '';
                if (($r['BAS_DD'] ?? '') !== str_replace('-','',$day) || ($r['MKT_NM'] ?? '') !== $market ||
                    !preg_match('/^[0-9][A-Z0-9]{5}$/D',$code) || isset($seen[$code])) {
                    throw new \RuntimeException('Invalid KRX identity or date');
                }
                $seen[$code] = true;
                $symbol = $code.'.'.$suffix;
                $name = trim($r['ISU_NM'] ?? '');
                $amount = $r['ACC_TRDVAL'] ?? null;
                if ($name==='' || !is_numeric($amount)) throw new \RuntimeException('Invalid KRX turnover');
                if ($amount<=0 || KrAmountLeadersClient::excludedFromAmountRank($name)) continue;
                $pool[] = ['symbol'=>$symbol,'name'=>$name,'won'=>(int)$amount];
                $bar = self::bar([$r['TDD_OPNPRC']??null,$r['TDD_HGPRC']??null,$r['TDD_LWPRC']??null,
                    $r['TDD_CLSPRC']??null,$r['ACC_TRDVOL']??null]);
                if ($bar) $bars[$symbol] = $bar;
            }
        }
        return ['day'=>$day,'source'=>'KRX','leaders'=>self::rank($pool),'bars'=>$bars];
    }

    /** A missing session is never inferred from a different trading date. */
    public function exchange(string $day): ?array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day)) throw new \InvalidArgumentException('Invalid day');
        $path = $this->dir.'/'.$day.'.json';
        if (is_file($path)) {
            $stored = json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
            $data = $stored['data'] ?? [];
            if (($data['day']??null)!==$day || ($data['source']??null)!=='KRX' ||
                !hash_equals($stored['hash']??'',hash('sha256',json_encode($data,JSON_THROW_ON_ERROR)))) {
                throw new \RuntimeException('Damaged KRX cache '.$day);
            }
            return $data;
        }
        $keyFile = dirname(__DIR__).'/data/raw/research/historical-amount-top100-202510/.krx-auth-key';
        $key = $this->transport ? 'fixture' : trim(getenv('KRX_AUTH_KEY') ?: getenv('KRX_API_KEY') ?:
            (is_file($keyFile) ? file_get_contents($keyFile) : ''));
        if ($key==='') throw new \RuntimeException('KRX key unavailable');
        $markets = [];
        foreach (['KOSPI'=>'stk','KOSDAQ'=>'ksq'] as $market=>$prefix) {
            $url = 'https://data-dbg.krx.co.kr/svc/apis/sto/'.$prefix.'_bydd_trd?basDd='.str_replace('-','',$day);
            $markets[$market] = $this->get($url,['AUTH_KEY: '.$key])['OutBlock_1'] ?? null;
            if ($markets[$market]===[]) return null;
        }
        $data = self::fromExchange($day,$markets);
        if (!is_dir($this->dir) && !mkdir($this->dir,0770,true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create KRX cache');
        }
        Store::atomic($path,['hash'=>hash('sha256',json_encode($data,JSON_THROW_ON_ERROR)),'data'=>$data]);
        return $data;
    }

    /** Some legacy preferred shares use different class digits in the two fields.
     * Keep the quoted short code, never synthesize one from an ISIN. */
    private static function preferredCode(string $name, string $symbol, string $standard): ?string
    {
        // KRX short code and the distributor's class ISIN differ for this issue.
        if ($symbol==='A0220WL' && $standard==='KR70220WK021'
            && $name==='한화머시너리앤서비스홀딩스3우B') return '0220WL';
        if (!preg_match('/우B?$/uD',$name) ||
            !preg_match('/^A?([0-9]{5})([579])$/D',strtoupper(trim($symbol)),$m)) return null;
        $class = ['5'=>'1','7'=>'2','9'=>'3'][$m[2]];
        if (!preg_match('/^KR7'.$m[1].$class.'00[0-9]$/D',strtoupper(trim($standard)))) return null;
        return $m[1].$m[2];
    }

    public static function regularClose(string $day,array $quote): bool
    {
        $end = in_array($day,['2025-11-13','2026-11-19'],true)?'16:30':'15:30';
        return ($quote['marketStatus']??'')==='CLOSE' &&
            preg_match('/^'.preg_quote($day,'/').'T'.$end.':00(?:\.0+)?\+09:00$/D',$quote['localTradedAt']??'')===1;
    }

    /** Same-evening fallback while the official daily file is pending. */
    public function evening(string $day, array $extra, array $scan): array
    {
        $pool = $seen = $preferred = [];
        foreach (['KOSPI'=>'KS','KOSDAQ'=>'KQ'] as $market=>$suffix) {
            $accepted = 0;
            for ($page=1; $page<=12 && $accepted<self::LIMIT; ++$page) {
                $url = 'https://finance.daum.net/api/trend/trade_volume?page='.$page.
                    '&perPage=100&fieldName=accTradePrice&order=desc&market='.$market.'&pagination=true';
                $rows = $this->get($url,['Referer: https://finance.daum.net/domestic/market_upper'])['data'] ?? [];
                if (!$rows) break;
                foreach ($rows as $row) {
                    $name = trim($row['name'] ?? '');
                    $won = $row['accTradePrice'] ?? 0;
                    if (!is_numeric($won) || $won<=0 || KrAmountLeadersClient::excludedFromAmountRank($name)) continue;
                    $code = KrAmountLeadersClient::shortCode($row['symbolCode']??'', $row['code']??'');
                    if ($code===null) {
                        $code = self::preferredCode($name,$row['symbolCode']??'',$row['code']??'');
                        if ($code!==null) $preferred[$code.'.'.$suffix] = true;
                    }
                    if (!$code || !$name || isset($seen[$code])) {
                        $id = preg_replace('/[^A-Z0-9]/','',substr($row['symbolCode']??'',0,12));
                        throw new \RuntimeException("Invalid Daum listing $market page=$page symbol=$id");
                    }
                    $seen[$code] = true;
                    $pool[] = ['symbol'=>$code.'.'.$suffix,'name'=>$name,'won'=>(int)$won];
                    ++$accepted;
                }
            }
            if ($accepted<self::LIMIT) throw new \RuntimeException('Incomplete Daum market');
        }
        $leaders = self::rank($pool);
        // The independent Type1 scan skips the conflicting class codes. Compare
        // all 100 positions on its universe without removing them from TOP500.
        $comparable = array_diff_key($leaders,$preferred);
        if (count($comparable)<100 || array_slice(array_keys($comparable),0,100)!==array_column($scan,'yahoo')) {
            throw new \RuntimeException('TOP100 differs from closing scan');
        }
        $bars = [];
        $symbols = array_unique(array_merge(array_keys($leaders),$extra));
        foreach (array_chunk($symbols,40) as $batch) {
            $codes = array_map(static fn($s)=>substr($s,0,6),$batch);
            $url = 'https://polling.finance.naver.com/api/realtime/domestic/stock/'.implode(',',$codes);
            $quotes = $this->get($url,['Referer: https://finance.naver.com/'])['datas'] ?? [];
            if (!$quotes) throw new \RuntimeException('Empty Naver batch');
            foreach ($quotes as $q) {
                $sym = ($q['itemCode']??'').'.'.($q['stockExchangeType']['code']??'');
                if (!in_array($sym,$batch,true) || isset($bars[$sym])) throw new \RuntimeException('Naver identity mismatch');
                // Only the KRX closing print. Never substitute integrated or after-hours quotes.
                if (!self::regularClose($day,$q)) continue;
                $bar = self::bar([$q['openPriceRaw']??null,$q['highPriceRaw']??null,$q['lowPriceRaw']??null,
                    $q['closePriceRaw']??null,$q['accumulatedTradingVolumeRaw']??null]);
                if ($bar) $bars[$sym] = $bar;
            }
        }
        if (count(array_intersect_key($bars,$leaders))<self::LIMIT*0.95) {
            throw new \RuntimeException('Incomplete closing quotes');
        }
        return ['day'=>$day,'source'=>'Daum/Naver','leaders'=>$leaders,'bars'=>$bars];
    }
}
