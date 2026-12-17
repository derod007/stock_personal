"""Read-only Toss minute quotes for the independent close replay. No order endpoints."""
import ctypes
import datetime as dt
import json
import os
import re
import sys
import time
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

HOST = 'https://openapi.tossinvest.com'
TARGET = 'Noramu/leader-m15-v1'
KST = dt.timezone(dt.timedelta(hours=9))
DELAYED_SESSIONS = {'2025-11-13', '2026-11-19'}


def vault(pair=None):
    """A generic credential local to the scheduled Windows user, never a repo file."""
    if os.name != 'nt':
        raise RuntimeError('credentials')
    from ctypes import wintypes as w

    class Credential(ctypes.Structure):
        _fields_ = [('flags', w.DWORD), ('type', w.DWORD), ('target', w.LPWSTR),
                    ('comment', w.LPWSTR), ('last', w.FILETIME), ('size', w.DWORD),
                    ('blob', w.LPVOID), ('persist', w.DWORD), ('count', w.DWORD),
                    ('attributes', w.LPVOID), ('alias', w.LPWSTR), ('user', w.LPWSTR)]

    api = ctypes.WinDLL('Advapi32', use_last_error=True)
    if pair is not None:
        buf = ctypes.create_string_buffer(json.dumps(pair).encode('ascii'))
        item = Credential(type=1, target=TARGET, size=len(buf)-1, blob=ctypes.addressof(buf),
                          persist=2, user='Noramu leader candles')
        if not api.CredWriteW(ctypes.byref(item), 0):
            raise RuntimeError('vault_write')
        return
    ptr = ctypes.POINTER(Credential)()
    if not api.CredReadW(ctypes.c_wchar_p(TARGET), 1, 0, ctypes.byref(ptr)):
        raise RuntimeError('credentials')
    try:
        return json.loads(ctypes.string_at(ptr.contents.blob, ptr.contents.size))
    finally:
        api.CredFree(ptr)


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


client = build_opener(NoRedirect(), ProxyHandler({}))


def call(request):
    for attempt in range(3):
        try:
            with client.open(request, timeout=12) as response:
                return json.load(response)
        except HTTPError as exc:
            exc.close()
            if exc.code not in (429, 500, 502, 503, 504) or attempt == 2:
                raise RuntimeError('http_' + str(exc.code)) from None
        except (OSError, ValueError):
            if attempt == 2:
                raise RuntimeError('connection') from None
        time.sleep(2**attempt)


def token(pair):
    payload = urlencode(dict(grant_type='client_credentials', client_id=pair[0],
                             client_secret=pair[1])).encode('ascii')
    return call(Request(HOST+'/oauth2/token', data=payload))['access_token']


def setup():
    import tkinter as tk
    from tkinter import simpledialog, messagebox
    root = tk.Tk()
    root.withdraw()
    root.attributes('-topmost', True)
    title = '노라무 · 주도주 15분 모의매매'
    try:
        pair = []
        for label, prefix in [('Client ID', 'tsck_live_'), ('Client Secret', 'tssk_live_')]:
            while True:
                value = simpledialog.askstring(title,
                    '매일 장 마감 후 토스 1분봉 자동 조회용입니다.\n'
                    '인증 후 현재 Windows 사용자 자격 증명 관리자에 저장합니다.\n'
                    '기존에 등록했다면 교체합니다. 취소하면 저장하지 않습니다.\n'
                    f'재발급한 {label} 값만 입력하세요 ({prefix}…)', parent=root, show='*')
                if value is None:
                    return 'cancelled'
                if re.fullmatch(prefix+r'[A-Za-z0-9_-]+', value.strip()):
                    pair.append(value.strip())
                    break
        token(pair)
        vault(pair)
        if vault() != pair:
            raise RuntimeError('vault_write')
        return 'configured'
    except Exception:
        messagebox.showerror(title, '인증 또는 등록을 확인하지 못했습니다.', parent=root)
        raise
    finally:
        root.destroy()


def local(ts):
    value = dt.datetime.fromisoformat(ts)
    if value.tzinfo is None:
        raise ValueError()
    return value.astimezone(KST)


def candles(code, day, access):
    if not re.fullmatch(r'[0-9][0-9A-Z]{5}', code):
        raise ValueError()
    shift = dt.timedelta(hours=int(day in DELAYED_SESSIONS))
    lower = local(day+'T09:01:00+09:00') + shift
    end = local(day+'T15:30:00+09:00') + shift
    cursor = end.isoformat()
    rows = {}
    for _ in range(4):
        time.sleep(.32)
        query = urlencode(dict(symbol=code, interval='1m', before=cursor, count=200, adjusted='false'))
        result = call(Request(HOST+'/api/v1/candles?'+query,
                              headers={'Authorization': 'Bearer '+access}))['result']
        batch = result['candles']
        for row in batch:
            ts = local(row['timestamp'])
            if ts > local(cursor):
                raise ValueError()
            if ts < lower:
                continue
            if row['currency'] != 'KRW' or ts.second or ts.microsecond:
                raise ValueError()
            bar = [int(row[k]) for k in ('openPrice','highPrice','lowPrice','closePrice','volume')]
            if ts in rows and bar != rows[ts]:
                raise ValueError()
            rows[ts] = bar
        nxt = result.get('nextBefore')
        if not batch or not nxt or min(local(r['timestamp']) for r in batch) <= lower:
            break
        if local(nxt) >= local(cursor):
            raise ValueError()
        cursor = nxt
    # Regular session, or a delayed open (first trading day). Other sessions fail closed.
    start = min(rows, default=None)
    if start not in (lower, lower+dt.timedelta(hours=1)) or (start != lower and
            not (day[5:7]=='01' and int(day[-2:]) <= 7)):
        return []
    if len(rows) != int((end-start).total_seconds()/60)+1:
        return []
    return [[ts.hour*60+ts.minute, *rows[ts]] for ts in sorted(rows)]


def main():
    if sys.argv[1:] == ['--setup']:
        return {'status': setup()}
    pair = vault()
    if sys.argv[1:] == ['--check']:
        return {'status': 'configured'}
    data = json.load(sys.stdin)
    access = token(pair)
    result = {}
    for symbol in data['symbols']:
        try:
            result[symbol] = candles(symbol[:6], data['day'], access)
        except (ValueError, KeyError, TypeError, RuntimeError):
            result[symbol] = None
    return {'status': 'ok', 'bars': result}


if __name__ == '__main__':
    try:
        print(json.dumps(main()))
    except Exception as exc:
        reason = str(exc)
        if not re.fullmatch(r'credentials|vault_write|http_\d{3}|connection', reason):
            reason = 'provider'
        print(json.dumps({'status': reason}))
        sys.exit(1)
