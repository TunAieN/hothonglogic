"""Strict UTF-8 JSON from PowerShell, independent of Windows ANSI/OEM pages.

Process command lines are never printed on failure. Invalid inventory cannot
authorize a stop. Both coordinators and HTTP cleanup use this single producer.
"""
import json, subprocess

POWERSHELL = 'C:/Program Files/PowerShell/7/pwsh.exe'
PREFIX = "[Console]::OutputEncoding=[System.Text.UTF8Encoding]::new($false,$true);$OutputEncoding=[Console]::OutputEncoding;$ErrorActionPreference='Stop';"

class InventoryError(RuntimeError):
    pass

def structured(command, timeout=15):
    try:
        result = subprocess.run([POWERSHELL, '-NoProfile', '-NonInteractive', '-Command', PREFIX+command],
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout, creationflags=0x08000000)
    except subprocess.TimeoutExpired as error:
        raise InventoryError('Process inventory timed out; ownership not verified') from error
    if result.returncode:
        raise InventoryError('Process inventory command failed; ownership not verified (exit '+str(result.returncode)+')')
    try:
        return json.loads(result.stdout.decode('utf-8-sig', errors='strict'))
    except (UnicodeError, ValueError) as error:
        raise InventoryError('Process inventory returned invalid UTF-8/JSON; ownership not verified') from error

def processes():
    rows = structured("[Console]::Write((ConvertTo-Json -Depth 3 -Compress -InputObject @(Get-CimInstance Win32_Process | Select-Object ProcessId,ParentProcessId,Name,ExecutablePath,CommandLine,CreationDate)))")
    if not isinstance(rows, list) or any(not isinstance(x, dict) or type(x.get('ProcessId')) is not int or type(x.get('ParentProcessId')) is not int or not isinstance(x.get('CreationDate'), str) for x in rows):
        raise InventoryError('Invalid process identity schema; ownership not verified')
    return rows

def listener_pids(port):
    rows = structured("[Console]::Write((ConvertTo-Json -Compress -InputObject @(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object LocalPort -eq "+str(int(port))+" | Select-Object -ExpandProperty OwningProcess -Unique)))")
    if not isinstance(rows, list) or any(type(x) is not int for x in rows):
        raise InventoryError('Invalid listener identity schema')
    return set(rows)
