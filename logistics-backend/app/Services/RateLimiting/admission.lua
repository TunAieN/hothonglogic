-- KEYS[1] readiness; ARGV[1:2] are verified by the shared guard.
-- No writes occur until all keys, values, limits and serialized replacements validate.
-- ONE MSET commits all budgets. No EXPIRE or second mutation can fail after that commit.
local op, ticket = ARGV[3], ARGV[4]
local spec = cjson.decode(ARGV[5])
if #spec ~= #KEYS - 1 or #spec < 1 or #spec > 8 then return redis.error_reply('VTO_SPEC') end
local now = tonumber(redis.call('TIME')[1])
local indexRaw = redis.call('GET', KEYS[1]..':index')
if not indexRaw then return redis.error_reply('VTO_INDEX_MISSING') end
local index = cjson.decode(indexRaw)
if type(index) ~= 'table' then return redis.error_reply('VTO_INDEX') end
local states, blocked, writes = {}, nil, {}
for i, rule in ipairs(spec) do
    local raw = redis.call('GET', KEYS[i+1])
    if (index[KEYS[i+1]] == true) ~= (raw ~= false) then return redis.error_reply('VTO_STATE_MISSING') end
    index[KEYS[i+1]] = true
    local s = nil
    if raw then
        s = cjson.decode(raw)
        if type(s) ~= 'table' or s.v ~= 1 or type(s.used) ~= 'number' or s.used < 0 or s.used > 1000000
            or s.used ~= math.floor(s.used) or type(s.expires) ~= 'number'
            or s.expires ~= math.floor(s.expires) or s.seconds ~= rule.seconds
            or type(s.pending) ~= 'table' then return redis.error_reply('VTO_STATE') end
        local pending = 0
        for k,v in pairs(s.pending) do
            pending = pending + 1
            if type(k) ~= 'string' or #k ~= 32 or not string.match(k, '^[a-f0-9]+$') or v ~= true or pending > s.used then
                return redis.error_reply('VTO_PENDING')
            end
        end
    end
    if not s or s.expires <= now then
        s = {v=1, used=0, expires=op == 'admit' and now+rule.seconds or now, seconds=rule.seconds, pending={}}
    end
    states[i] = s
    if s.used >= rule.limit and (not blocked or s.expires > blocked.expires) then
        blocked = {limit=rule.limit, expires=s.expires}
    end
end
local count = 0
for k,v in pairs(index) do
    count = count + 1
    if type(k) ~= 'string' or v ~= true or count > 50000 then return redis.error_reply('VTO_INDEX_CAPACITY') end
end
if op == 'admit' and blocked then
    return {0, blocked.limit, 0, math.max(1, blocked.expires-now), blocked.expires}
end
local remaining, selected, reset = 1000001, 0, 0
for i,s in ipairs(states) do
    if op == 'admit' then
        s.used = s.used + 1
        if ticket ~= '' then s.pending[ticket] = true end
    elseif op == 'clear' then
        s.used, s.expires, s.pending = 0, now, {}
    elseif op == 'refund' or op == 'settle' then
        if s.pending[ticket] then
            s.pending[ticket] = nil
            if op == 'refund' then s.used = s.used - 1 end
        end
    else return redis.error_reply('VTO_OPERATION') end
    if spec[i].limit-s.used < remaining then
        remaining, selected, reset = spec[i].limit-s.used, spec[i].limit, s.expires
    end
    writes[#writes+1], writes[#writes+2] = KEYS[i+1], cjson.encode(s)
end
writes[#writes+1], writes[#writes+2] = KEYS[1]..':index', cjson.encode(index)
redis.call('MSET', unpack(writes))
return {1, selected, remaining, 0, reset}
