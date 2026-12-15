import ctypes
k=ctypes.WinDLL('kernel32',use_last_error=True);ps=ctypes.WinDLL('psapi')
class Mem(ctypes.Structure):_fields_=[('cb',ctypes.c_ulong),('faults',ctypes.c_ulong),('peak',ctypes.c_size_t),('rss',ctypes.c_size_t),('qpp',ctypes.c_size_t),('qp',ctypes.c_size_t),('qnp',ctypes.c_size_t),('qn',ctypes.c_size_t),('page',ctypes.c_size_t),('peakpage',ctypes.c_size_t)]
k.OpenProcess.restype=ctypes.c_void_p;k.OpenProcess.argtypes=[ctypes.c_ulong,ctypes.c_int,ctypes.c_ulong];k.CloseHandle.argtypes=[ctypes.c_void_p];ps.GetProcessMemoryInfo.argtypes=[ctypes.c_void_p,ctypes.POINTER(Mem),ctypes.c_ulong]
def memory(pid):
 h=k.OpenProcess(0x410,False,pid)
 if not h:raise RuntimeError('Owned QA process absent')
 try:
  m=Mem();m.cb=ctypes.sizeof(m)
  if not ps.GetProcessMemoryInfo(h,ctypes.byref(m),m.cb):raise RuntimeError('Cannot measure owned process')
  return {'rss':m.rss,'peak':m.peak,'private_commit':m.page}
 finally:k.CloseHandle(h)
class Basic(ctypes.Structure):_fields_=[('process_time',ctypes.c_longlong),('job_time',ctypes.c_longlong),('flags',ctypes.c_ulong),('minws',ctypes.c_size_t),('maxws',ctypes.c_size_t),('processes',ctypes.c_ulong),('affinity',ctypes.c_size_t),('priority',ctypes.c_ulong),('scheduling',ctypes.c_ulong)]
class IO(ctypes.Structure):_fields_=[(x,ctypes.c_ulonglong)for x in ['read_ops','write_ops','other_ops','read_bytes','write_bytes','other_bytes']]
class Extended(ctypes.Structure):_fields_=[('basic',Basic),('io',IO),('process_memory',ctypes.c_size_t),('job_memory',ctypes.c_size_t),('peak_process',ctypes.c_size_t),('peak_job',ctypes.c_size_t)]
k.CreateJobObjectW.restype=ctypes.c_void_p;k.SetInformationJobObject.argtypes=[ctypes.c_void_p,ctypes.c_int,ctypes.c_void_p,ctypes.c_ulong];k.AssignProcessToJobObject.argtypes=[ctypes.c_void_p,ctypes.c_void_p]
class MemoryJob:
 def __init__(self,process,mib=128,kill_on_close=True):
  self.handle=k.CreateJobObjectW(None,None);limits=Extended();limits.basic.flags=0x100|0x200|(0x2000 if kill_on_close else 0);limits.process_memory=mib*1024**2;limits.job_memory=mib*1024**2
  if not self.handle or not k.SetInformationJobObject(self.handle,9,ctypes.byref(limits),ctypes.sizeof(limits))or not k.AssignProcessToJobObject(self.handle,int(process._handle)):
   error=ctypes.get_last_error();process.terminate();raise RuntimeError('QA memory containment refused:'+str(error))
 def close(self):
  if self.handle:k.CloseHandle(self.handle);self.handle=None
