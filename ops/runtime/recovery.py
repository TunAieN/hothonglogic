"""Quiescent recovery of one enrolled Development backend, never PID-only kill.

Caller holds its family command lease. OS writer/admission locks stay in place.
Only control metadata is archived; Redis and business storage are never removed.
"""
from pathlib import Path
import json, time, os
from process_identity import validate_apache, stop_verified_apache, creation_microseconds
from process_inventory import processes, listener_pids
from command_lock import command_lock

def read(file):return json.loads(Path(file).read_text(encoding='utf-8-sig'))

def matching_owner(rows, pid, marker, recorded_before=None):
    row=next((r for r in rows if r['ProcessId']==pid),None)
    if row:
        from process_identity import arguments,normalized
        args=arguments(row.get('CommandLine')or'')
        profiles=[args[i+1]for i,x in enumerate(args[:-1])if x=='--profile']
        if '_supervise'not in args or len(profiles)!=1 or normalized(profiles[0])!=normalized(marker) or row.get('Name','').lower()not in ['python.exe','pythonw.exe']:
            if recorded_before is not None and creation_microseconds(row['CreationDate'])/1e6-11644473600>recorded_before:
                return None # Proved reuse after metadata publication; never stop it.
            raise RuntimeError('Recorded coordinator/supervisor PID was reused; ownership mismatch, no recovery')
    return row

def apache_plan(rows, executable, config, listeners):
    # Take fresh identities, never feed legacy state PIDs into a stop operation.
    from process_identity import normalized
    selected=[r for r in rows if r.get('Name','').lower()=='httpd.exe' and normalized(config) in normalized(r.get('CommandLine')or'')]
    for row in selected:validate_apache(row,executable,config)
    ids={r['ProcessId']for r in selected}
    if listeners-ids:raise RuntimeError('Backend listener has unverified ownership; no process stopped')
    for row in selected:
        parent=next((r for r in selected if r['ProcessId']==row['ParentProcessId']),None)
        if parent and creation_microseconds(row['CreationDate'])<creation_microseconds(parent['CreationDate']):
            raise RuntimeError('Apache parent PID reused; no process stopped')
    return sorted(selected,key=lambda r:r['ParentProcessId']in ids)

def recover_backend(p, control_key='control'):
    v=Path(p['runtime']);c=Path(p[control_key]);statefile=v/'state.json';coordinator=c/'coordinator.json'
    if not statefile.exists() and not coordinator.exists():return False
    state=read(statefile)if statefile.exists()else{}
    if not state:
        control_record=read(coordinator)if coordinator.exists()else{}
        if control_record.get('mode')=='backend-development':state={'mode':'backend-development'}
        elif p.get('_backend_dev') and (v/'last-stop.json').exists():
            stopped=read(v/'last-stop.json')
            if stopped.get('drained')and stopped.get('processes')and all(x.get('name')in ['httpd.exe','conhost.exe']for x in stopped['processes']) and not listener_pids(p['ports']['backend']):
                state={'mode':'backend-development'}
    if state.get('mode')!='backend-development':raise RuntimeError('Recovery requires exact Backend Development state; other modes need ownership review')
    rows=processes();marker=p['_file']
    coord=matching_owner(rows,read(coordinator)['pid'],marker,coordinator.stat().st_mtime)if coordinator.exists()else None
    sup=matching_owner(rows,state.get('supervisor_pid'),marker,statefile.stat().st_mtime if statefile.exists()else None)
    heartbeat=read(v/'supervisor.json')if(v/'supervisor.json').exists()else{}
    if coord and sup and abs(time.time()-heartbeat.get('epoch_seconds',0))<=10:return False
    if coord:return False # Normal stop/restart asks this verified live owner to drain.
    if(c/'starting.json').exists():
        pending=read(c/'starting.json')
        if matching_owner(rows,pending['pid'],marker,(c/'starting.json').stat().st_mtime):
            raise RuntimeError('Startup reservation PID is still live; no stale recovery or duplicate launch')
    if sup:
        # A live verified supervisor owns its child handles. Ask it to drain.
        (v/'pause').write_text('verified orphan coordinator recovery',encoding='utf-8')
        (v/'stop').write_text('graceful orphan supervisor drain',encoding='utf-8')
        deadline=time.monotonic()+65
        while any(r['ProcessId']==sup['ProcessId']for r in processes()):
            if time.monotonic()>=deadline:raise RuntimeError('Verified orphan supervisor did not drain; no forced stop')
            time.sleep(.2)
        heartbeat=read(v/'supervisor.json')if(v/'supervisor.json').exists()else{}
    # Locks are acquired, never deleted/replaced. A retained writer aborts recovery.
    import runtime as engine
    lease=engine.lock(Path(__file__).parent/'private'/('mysql-127.0.0.1-'+str(p['db_port'])+'-'+p['db_name']+'.writer.lock'))
    try:
        with command_lock(v/'admission.lock',timeout=5,action='Verified stale Backend Development recovery'):
            if abs(time.time()-heartbeat.get('epoch_seconds',0))<=10 and heartbeat.get('admissions'):
                raise RuntimeError('Recent open admissions require ownership review')
            rows=processes()
            folder=c/('recovery-'+str(time.time_ns()));folder.mkdir(parents=True)
            # Archive a marker only when its process is gone or provably newer.
            for file in(v/'active').glob('*.json'):
                record=read(file);row=next((r for r in rows if r['ProcessId']==record['pid']),None)
                if row and creation_microseconds(row['CreationDate'])/1e6-11644473600<=record['start']:
                    raise RuntimeError('An admitted request may still be running; recovery refused')
                file.rename(folder/('request-'+file.name))
            plan=apache_plan(rows,p['apache'],str(v/'apache.conf'),listener_pids(p['ports']['backend']))
            stopped=[]
            for row in plan:
                stopped.append({'pid':row['ProcessId'],'created':row['CreationDate'],'result':stop_verified_apache(row,p['apache'],str(v/'apache.conf'),processes)})
            deadline=time.monotonic()+5
            while engine.listening(p['ports']['backend'])and time.monotonic()<deadline:time.sleep(.1)
            if engine.listening(p['ports']['backend']):raise RuntimeError('Backend port still occupied; state preserved')
            # Another profile/worker must still be absent before retiring metadata.
            for file in [statefile,v/'supervisor.json',v/'apache.pid',v/'pause',v/'stop',coordinator,c/'starting.json',c/'stop']:
                if file.exists():file.rename(folder/((('control-'if file.parent==c else'http-')+file.name)))
            (folder/'recovery.json').write_text(json.dumps({'time':time.time(),'verified_quiescent':True,'stopped':stopped,'redis_untouched':True,'writer_lock_retained':True},indent=2),encoding='utf-8')
            print('Verified stale Backend Development metadata archived; Redis/MySQL/frontends preserved',flush=True)
            return True
    finally:lease.close()

class RetainedRedis:
    """Observe the exact existing process; Redis shutdown still uses its ACL API."""
    def __init__(self,p,record):
        from process_identity import kernel,normalized
        import ctypes
        from ctypes import wintypes
        self.pid=record['pid'];self.kernel=kernel
        self.handle=kernel.OpenProcess(0x1000|0x100000,False,self.pid)
        if not self.handle:raise RuntimeError('Cannot acquire retained Redis identity handle')
        try:
            created=wintypes.FILETIME();other=[wintypes.FILETIME()for _ in range(3)]
            if not kernel.GetProcessTimes(self.handle,ctypes.byref(created),*[ctypes.byref(x)for x in other]):raise RuntimeError('Cannot verify retained Redis creation time')
            if ((created.dwHighDateTime<<32)|created.dwLowDateTime)//10!=creation_microseconds(record['creation_date']):raise RuntimeError('Retained Redis PID reused; no adoption')
            buffer=ctypes.create_unicode_buffer(32768);length=wintypes.DWORD(len(buffer))
            if not kernel.QueryFullProcessImageNameW(self.handle,0,buffer,ctypes.byref(length))or normalized(buffer.value)!=normalized(p['memurai']):raise RuntimeError('Retained Redis handle executable mismatch')
        except BaseException:self.close();raise
    def poll(self):
        result=self.kernel.WaitForSingleObject(self.handle,0)
        if result==0:return 0
        if result==258:return None
        raise RuntimeError('Cannot observe retained Redis handle')
    def wait(self,timeout):
        if self.kernel.WaitForSingleObject(self.handle,int(timeout*1000))!=0:raise RuntimeError('Retained Redis shutdown deadline')
        return 0
    def close(self):
        if self.handle:self.kernel.CloseHandle(self.handle);self.handle=None
