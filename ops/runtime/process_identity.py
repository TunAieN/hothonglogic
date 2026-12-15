"""Stop an already-quiescent Apache process through a verified Windows handle."""
from pathlib import Path
import ctypes,ntpath,datetime
from ctypes import wintypes

kernel=ctypes.WinDLL('kernel32',use_last_error=True);shell=ctypes.WinDLL('shell32',use_last_error=True)
shell.CommandLineToArgvW.argtypes=[wintypes.LPCWSTR,ctypes.POINTER(ctypes.c_int)];shell.CommandLineToArgvW.restype=ctypes.POINTER(wintypes.LPWSTR)
kernel.LocalFree.argtypes=[wintypes.HLOCAL];kernel.LocalFree.restype=wintypes.HLOCAL
kernel.OpenProcess.argtypes=[wintypes.DWORD,wintypes.BOOL,wintypes.DWORD];kernel.OpenProcess.restype=wintypes.HANDLE
kernel.CloseHandle.argtypes=[wintypes.HANDLE]
kernel.GetProcessTimes.argtypes=[wintypes.HANDLE,*([ctypes.POINTER(wintypes.FILETIME)]*4)]
kernel.QueryFullProcessImageNameW.argtypes=[wintypes.HANDLE,wintypes.DWORD,wintypes.LPWSTR,ctypes.POINTER(wintypes.DWORD)]
kernel.TerminateProcess.argtypes=[wintypes.HANDLE,wintypes.UINT]
kernel.WaitForSingleObject.argtypes=[wintypes.HANDLE,wintypes.DWORD];kernel.WaitForSingleObject.restype=wintypes.DWORD

def normalized(path):return ntpath.normcase(ntpath.normpath(str(path)))

def arguments(command):
 count=ctypes.c_int();pointer=shell.CommandLineToArgvW(command,ctypes.byref(count))
 if not pointer:raise RuntimeError('Cannot parse owned process command line')
 try:return[pointer[i]for i in range(count.value)]
 finally:kernel.LocalFree(pointer)

def validate_apache(record,apache,config):
 if record.get('Name','').lower()!='httpd.exe'or normalized(record.get('ExecutablePath')or'')!=normalized(apache):raise RuntimeError('Apache executable identity mismatch; no termination')
 args=arguments(record.get('CommandLine')or'');configs=[args[i+1]for i,x in enumerate(args[:-1])if x.lower()=='-f']
 if len(configs)!=1 or normalized(configs[0])!=normalized(config):raise RuntimeError('Apache exact config identity mismatch; no termination')

def creation_microseconds(value):
 date=datetime.datetime.fromisoformat(value).astimezone(datetime.timezone.utc);delta=date-datetime.datetime(1601,1,1,tzinfo=datetime.timezone.utc)
 return(delta.days*86400+delta.seconds)*1000000+delta.microseconds

def descendant_ids(rows, roots):
 # Windows retains the numeric ParentProcessId after a parent exits. A process
 # older than the current parent identity is never that parent's descendant.
 by_pid={row['ProcessId']:row for row in rows};family=set(roots)
 for _ in range(16):
  found={row['ProcessId']for row in rows if row['ParentProcessId']in family
         and row['ParentProcessId']in by_pid
         and creation_microseconds(row['CreationDate'])>=creation_microseconds(by_pid[row['ParentProcessId']]['CreationDate'])}-family
  if not found:break
  family.update(found)
 return family

def stop_verified_apache(record,apache,config,current_processes):
 current=next((x for x in current_processes()if x['ProcessId']==record['ProcessId']),None)
 if current is None:return'already_exited'
 if current['CreationDate']!=record['CreationDate']:raise RuntimeError('Apache PID reused; no termination')
 validate_apache(current,apache,config)
 handle=kernel.OpenProcess(0x1000|0x0001|0x100000,False,current['ProcessId'])
 if not handle:
  if ctypes.get_last_error()==87:return'already_exited'
  raise RuntimeError('Cannot open verified Apache process; no termination')
 try:
  if kernel.WaitForSingleObject(handle,0)==0:return'already_exited'
  created=wintypes.FILETIME();exited=wintypes.FILETIME();kt=wintypes.FILETIME();ut=wintypes.FILETIME()
  if not kernel.GetProcessTimes(handle,ctypes.byref(created),ctypes.byref(exited),ctypes.byref(kt),ctypes.byref(ut)):raise RuntimeError('Cannot verify Apache handle creation time')
  ticks=(created.dwHighDateTime<<32)|created.dwLowDateTime
  if ticks//10!=creation_microseconds(current['CreationDate']):raise RuntimeError('Apache identity changed before handle acquisition; no termination')
  buffer=ctypes.create_unicode_buffer(32768);length=wintypes.DWORD(len(buffer))
  if not kernel.QueryFullProcessImageNameW(handle,0,buffer,ctypes.byref(length))or normalized(buffer.value)!=normalized(apache):raise RuntimeError('Apache handle executable mismatch; no termination')
  if not kernel.TerminateProcess(handle,0):
   if kernel.WaitForSingleObject(handle,0)==0:return'already_exited'
   raise RuntimeError('Verified Apache quiescent stop failed')
  if kernel.WaitForSingleObject(handle,30000)!=0:raise RuntimeError('Verified Apache stop deadline exceeded')
  return'stopped_verified_handle'
 finally:kernel.CloseHandle(handle)
