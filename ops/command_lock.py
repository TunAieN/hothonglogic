"""Bounded Windows byte-range lease, compatible with existing CRT lock files.

The OS lock is authoritative. The sidecar only explains contention and never
permits removal, takeover, or process termination.
"""
from pathlib import Path
from ctypes import wintypes
import ctypes, json, msvcrt, os, sys, time, uuid

kernel = ctypes.WinDLL('kernel32', use_last_error=True)
class Overlapped(ctypes.Structure):
    _fields_ = [('internal', ctypes.c_size_t), ('internal_high', ctypes.c_size_t),
                ('offset', wintypes.DWORD), ('offset_high', wintypes.DWORD),
                ('event', wintypes.HANDLE)]
kernel.LockFileEx.argtypes = [wintypes.HANDLE, wintypes.DWORD, wintypes.DWORD,
                             wintypes.DWORD, wintypes.DWORD, ctypes.POINTER(Overlapped)]
kernel.UnlockFileEx.argtypes = [wintypes.HANDLE, wintypes.DWORD, wintypes.DWORD,
                               wintypes.DWORD, ctypes.POINTER(Overlapped)]
_held = {}

def _owner(path):
    try:
        record = json.loads(path.read_text(encoding='utf-8'))
        if record.get('status') == 'held':
            return f"last recorded holder PID {record['pid']}, action {record['action']}, since {record['acquired_at']} (advisory)"
    except (OSError, ValueError, KeyError):
        pass
    return 'holder unavailable; an older launcher may have no owner record'

class CommandLease:
    def __init__(self, path, timeout=15, action=None):
        self.path = Path(path).resolve()
        self.key = os.path.normcase(str(self.path))
        self.file = None
        self.locked = False
        self.metadata = self.path.with_name(self.path.name+'.owner.json')
        if self.key in _held:
            raise RuntimeError(f'Nested runtime command lock in PID {os.getpid()}: {self.path}; parent action must release before child/next action')
        if timeout < 0 or timeout > 100:
            raise ValueError('Command lock timeout must be between 0 and 100 seconds')
        try:
            self.file = self.path.open('a+b')
            os.set_inheritable(self.file.fileno(), False)
            self.handle = msvcrt.get_osfhandle(self.file.fileno())
            self.overlapped = Overlapped()
            deadline = time.monotonic()+timeout
            announced = False
            while not kernel.LockFileEx(self.handle, 3, 0, 1, 0, ctypes.byref(self.overlapped)):
                code = ctypes.get_last_error()
                if code != 33:  # ERROR_LOCK_VIOLATION, distinct from ACL denial (5).
                    raise OSError(code, f'Cannot acquire runtime lock {self.path}: {ctypes.FormatError(code)}')
                holder = _owner(self.metadata)
                if time.monotonic() >= deadline:
                    raise RuntimeError(f'Runtime command busy after {timeout:g}s: {self.path}; {holder}. Current runtime was not stopped; inspect ownership before retrying.')
                if not announced:
                    print(f'Waiting at most {timeout:g}s for runtime command: {holder}', file=sys.stderr, flush=True)
                    announced = True
                time.sleep(min(.1, max(0, deadline-time.monotonic())))
            self.locked = True
            _held[self.key] = self
            self.record = {'pid':os.getpid(), 'parent_pid':os.getppid(),
                           'action':action or (Path(sys.argv[0]).name+' '+(sys.argv[1] if len(sys.argv)>1 else 'command')),
                           'token':uuid.uuid4().hex, 'acquired_at':time.time(), 'status':'held'}
            self._publish(self.record)
        except BaseException:
            self.close()
            raise

    def _publish(self, record):
        temporary = self.metadata.with_name(self.metadata.name+'.'+uuid.uuid4().hex+'.tmp')
        try:
            temporary.write_text(json.dumps(record), encoding='utf-8')
            deadline = time.monotonic()+1.5
            while True:
                try:
                    os.replace(temporary, self.metadata)
                    break
                except OSError as error:
                    if getattr(error, 'winerror', None) not in (5, 32, 33) or time.monotonic() >= deadline:
                        raise
                    time.sleep(.02)
        finally:
            temporary.unlink(missing_ok=True)

    def close(self):
        if self.file is None:
            return
        try:
            if self.locked:
                try:
                    if hasattr(self, 'record'):
                        self._publish(dict(self.record, status='released', released_at=time.time()))
                finally:
                    # Closing also releases the OS lock if publishing/unlocking fails.
                    kernel.UnlockFileEx(self.handle, 0, 1, 0, ctypes.byref(self.overlapped))
        finally:
            self.file.close()
            self.file = None
            self.locked = False
            if _held.get(self.key) is self:
                del _held[self.key]

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        if hasattr(self, 'record'):
            self.record['outcome'] = exc[0].__name__ if exc and exc[0] else 'completed'
        self.close()

def command_lock(path, timeout=15, action=None):
    return CommandLease(path, timeout, action)
