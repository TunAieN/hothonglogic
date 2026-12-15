-- Hash protocol v2: bounded related fields, no whole-ledger read/serialization.
-- Common guard verifies ready/run_id. Exactly ONE final HSET mutates state.
local op, ticket, spec = ARGV[3], ARGV[4], cjson.decode(ARGV[5])
if type(spec) ~= 'table' or #spec < 1 or #spec > 8 then return redis.error_reply('VTO_SPEC') end
if redis.call('HGET', KEYS[2], '@format') ~= 'quota-hash-v2' then return redis.error_reply('VTO_LEDGER_FORMAT') end
local countRaw = redis.call('HGET', KEYS[2], '@count')
local count = tonumber(countRaw)
if not countRaw or not string.match(countRaw, '^%d+$') or not count or count < 0 or count > 50000
    or redis.call('HLEN', KEYS[2]) ~= 2*count+2 then return redis.error_reply('VTO_LEDGER_INTEGRITY') end
local now = tonumber(redis.call('TIME')[1])
local states, seen, added, blocked = {}, {}, 0, nil
for i, rule in ipairs(spec) do
    if type(rule) ~= 'table' or type(rule.field) ~= 'string' or #rule.field ~= 64
        or not string.match(rule.field, '^[a-f0-9]+$') or seen[rule.field]
        or type(rule.limit) ~= 'number' or rule.limit < 1 or rule.limit > 1000000 or rule.limit ~= math.floor(rule.limit)
        or type(rule.seconds) ~= 'number' or rule.seconds < 1 or rule.seconds > 86400 or rule.seconds ~= math.floor(rule.seconds) then return redis.error_reply('VTO_SPEC') end
    seen[rule.field] = true
    local marker = redis.call('HGET', KEYS[2], 'i:'..rule.field)
    local raw = redis.call('HGET', KEYS[2], 'b:'..rule.field)
    if (marker ~= false and marker ~= '1') or ((marker == '1') ~= (raw ~= false)) then return redis.error_reply('VTO_STATE_MISSING') end
    if not raw then added = added+1 end
    local s = nil
    if raw then
        s = cjson.decode(raw)
        if type(s) ~= 'table' or s.v ~= 1 or type(s.used) ~= 'number' or s.used < 0 or s.used > 1000000
            or s.used ~= math.floor(s.used) or type(s.expires) ~= 'number' or s.expires ~= math.floor(s.expires)
            or s.seconds ~= rule.seconds or type(s.pending) ~= 'table' then return redis.error_reply('VTO_STATE') end
        local pending = 0
        for k,v in pairs(s.pending) do
            pending = pending+1
            if type(k) ~= 'string' or #k ~= 32 or not string.match(k, '^[a-f0-9]+$') or v ~= true or pending > s.used then return redis.error_reply('VTO_PENDING') end
        end
    end
    if not s or s.expires <= now then s = {v=1, used=0, expires=op == 'admit' and now+rule.seconds or now, seconds=rule.seconds, pending={}} end
    states[i] = s
    if s.used >= rule.limit and (not blocked or s.expires > blocked.expires) then blocked = {limit=rule.limit, expires=s.expires} end
end
if count+added > 50000 then return redis.error_reply('VTO_LEDGER_CAPACITY') end
if op == 'admit' and blocked then return {0, blocked.limit, 0, math.max(1, blocked.expires-now), blocked.expires} end
local remaining, selected, reset, writes = 1000001, 0, 0, {}
for i,s in ipairs(states) do
    if op == 'admit' then
        s.used = s.used+1
        if ticket ~= '' then
            if #ticket ~= 32 or not string.match(ticket, '^[a-f0-9]+$') then return redis.error_reply('VTO_TICKET') end
            s.pending[ticket] = true
        end
    elseif op == 'clear' then s.used, s.expires, s.pending = 0, now, {}
    elseif op == 'refund' or op == 'settle' then
        if s.pending[ticket] then s.pending[ticket] = nil; if op == 'refund' then s.used = s.used-1 end end
    else return redis.error_reply('VTO_OPERATION') end
    if spec[i].limit-s.used < remaining then remaining, selected, reset = spec[i].limit-s.used, spec[i].limit, s.expires end
    writes[#writes+1] = 'b:'..spec[i].field; writes[#writes+1] = cjson.encode(s)
    writes[#writes+1] = 'i:'..spec[i].field; writes[#writes+1] = '1'
end
writes[#writes+1] = '@count'; writes[#writes+1] = tostring(count+added)
redis.call('HSET', KEYS[2], unpack(writes))
return {1, selected, remaining, 0, reset}
