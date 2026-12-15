"""Read-only proof of the enrolled, non-rewriting DB0 AOF and its checkpoint.

Replay only the durable SET/HSET effects used by the v2 stores. Unsupported
formats/commands, truncated transactions, changed prefixes and rewrites refuse
recovery. Never repair, truncate, seed, or connect to Redis here.
"""
from pathlib import Path
import hashlib, json, re, sys

def empty_base(data):
    if not re.fullmatch(b'REDIS[0-9]{4}', data[:9]):raise RuntimeError('AOF base header')
    # The enrolled base contains AUX metadata only, no DB/key records.
    pos=9
    def string():
        nonlocal pos
        n=data[pos];pos+=1
        if n<64:pos+=n
        elif n>>6==1:
            size=((n&63)<<8)|data[pos];pos+=1+size
        elif n in (192,193,194):pos+={192:1,193:2,194:4}[n]
        else:raise RuntimeError('Unsupported AOF base encoding')
    while pos<len(data) and data[pos]==250:
        pos+=1;string();string()
    if pos!=len(data)-9 or data[pos]!=255:raise RuntimeError('AOF base is not the enrolled empty DB')
    crc=0
    for byte in data[:-8]:
        crc^=byte
        for _ in range(8):crc=(crc>>1)^(0x95AC9329AC4BC9B5 if crc&1 else 0)
    if crc!=int.from_bytes(data[-8:],'little'):raise RuntimeError('AOF base checksum')

def commands(data):
    pos=0
    def line(marker):
        nonlocal pos
        end=data.find(b'\r\n',pos)
        if end<0 or data[pos:pos+1]!=marker:raise RuntimeError('Truncated/invalid AOF framing')
        value=data[pos+1:end]
        if not value.isdigit():raise RuntimeError('Invalid AOF length')
        pos=end+2;return int(value)
    while pos<len(data):
        count=line(b'*')
        if not 1<=count<=20000:raise RuntimeError('AOF argument limit')
        args=[]
        for _ in range(count):
            size=line(b'$')
            if pos+size+2>len(data) or data[pos+size:pos+size+2]!=b'\r\n':raise RuntimeError('Truncated AOF value')
            args.append(data[pos:pos+size]);pos+=size+2
        yield pos,args

def snapshot(db, settings):
    h=hashlib.sha256();counts={}
    for kind,tail in [('limiter','ledger'),('sessions','registry')]:
        prefix=('vto:'+settings[kind]['namespace']+':').encode();epoch=settings[kind]['epoch'].encode()
        if db.get(prefix+b'ready')!=epoch:raise RuntimeError('AOF epoch missing/changed')
        h.update(prefix+b'ready|'+epoch);key=prefix+tail.encode();values=db.get(key)
        if not isinstance(values,dict):raise RuntimeError('AOF registry missing')
        count=values.get(b'@count',b'')
        if not count.isdigit() or int(count)>=4500 or len(values)!=(2*int(count)+2 if kind=='limiter' else int(count)+2):raise RuntimeError('AOF registry integrity/capacity')
        if values.get(b'@format')!=(b'quota-hash-v2' if kind=='limiter' else b'session-hash-v2'):raise RuntimeError('AOF registry format')
        counts[kind]=int(count)
        for field,value in sorted(values.items()):h.update(key+b'|'+str(len(field)).encode()+b':'+field+b'|'+str(len(value)).encode()+b':'+value)
    return {'digest':h.hexdigest(),'counts':counts}

def verify(p, live):
    settings=json.loads(Path(p['redis_settings_path']).read_text(encoding='utf-8-sig'))
    expected=json.loads(Path(p['redis_checkpoint']).read_text(encoding='utf-8-sig'))
    folder=Path(p['redis_data'])/'appendonlydir';manifest=(folder/'appendonly.aof.manifest').read_bytes()
    rows=[line.split() for line in manifest.decode('ascii').splitlines()]
    bases=[r[1] for r in rows if len(r)>=6 and r[:1]==['file'] and r[4:6]==['type','b']]
    incr=[r[1] for r in rows if len(r)>=6 and r[:1]==['file'] and r[4:6]==['type','i']]
    if len(rows)!=2 or len(bases)!=1 or len(incr)!=1:raise RuntimeError('Unsupported AOF manifest/rewrite; checkpoint preserved')
    if any(Path(x).name!=x or '/' in x or '\\' in x for x in bases+incr):raise RuntimeError('AOF path escape')
    base=(folder/bases[0]).read_bytes();data=(folder/incr[0]).read_bytes();empty_base(base)
    offset=expected['aof_bytes']-len(base)
    if not 0<=offset<=len(data):raise RuntimeError('AOF shorter than accepted checkpoint')
    oldproof=expected.get('aof')
    proof={'base':bases[0],'base_sha256':hashlib.sha256(base).hexdigest(),'increment':incr[0],'prefix_bytes':len(data),'prefix_sha256':hashlib.sha256(data).hexdigest()}
    if oldproof:
        if any(oldproof[k]!=proof[k] for k in ['base','base_sha256','increment']) or oldproof['prefix_bytes']!=offset or oldproof['prefix_sha256']!=hashlib.sha256(data[:offset]).hexdigest():raise RuntimeError('Accepted AOF prefix changed')
    db={};transaction=False;matched=False
    allowed={('vto:'+settings[k]['namespace']+':'+tail).encode() for k,tail in [('limiter','ready'),('limiter','ledger'),('sessions','ready'),('sessions','registry')]}
    for end,args in commands(data):
        cmd=args[0].upper()
        if cmd==b'MULTI' and len(args)==1 and not transaction:transaction=True
        elif cmd==b'EXEC' and len(args)==1 and transaction:transaction=False
        elif cmd==b'SELECT' and args[1:]==[b'0']:pass
        elif cmd==b'SET' and len(args)==3 and args[1] in allowed:
            if not args[1].endswith(b':ready'):raise RuntimeError('AOF SET outside sentinel')
            db[args[1]]=args[2]
        elif cmd==b'HSET' and len(args)>=4 and len(args)%2==0 and args[1] in allowed:
            if not args[1].endswith((b':ledger',b':registry')):raise RuntimeError('AOF HSET outside registry')
            value=db.setdefault(args[1],{})
            if not isinstance(value,dict):raise RuntimeError('AOF key type changed')
            value.update(zip(args[2::2],args[3::2]))
        else:raise RuntimeError('Unsupported AOF operation; recovery refused')
        if end==offset and not transaction:
            accepted=snapshot(db,settings)
            if any(accepted[k]!=expected[k] for k in ['digest','counts']):raise RuntimeError('Checkpoint does not match its AOF boundary')
            matched=True
    if transaction or not matched:raise RuntimeError('Incomplete AOF transaction/checkpoint boundary')
    final=snapshot(db,settings)
    if any(final[k]!=live[k] for k in ['digest','counts']) or live['aof_bytes']!=len(base)+len(data):raise RuntimeError('Loaded Redis differs from complete AOF replay')
    if manifest!=(folder/'appendonly.aof.manifest').read_bytes() or len(data)!=(folder/incr[0]).stat().st_size:raise RuntimeError('AOF changed during quiescent verification')
    return proof

if __name__=='__main__':
    try:
        p=json.loads(Path(sys.argv[1]).read_text(encoding='utf-8-sig'));live=json.load(sys.stdin)
        print(json.dumps(verify(p,live)))
    except Exception as error:
        print('AOF verification failed: '+str(error),file=sys.stderr);sys.exit(2)
