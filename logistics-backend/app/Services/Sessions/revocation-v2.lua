-- Hash protocol v2, permanent revocations, no TTL/online GC. Related fields only.
-- HLEN + durable count detects field loss. One final HSET per mutation.
if redis.call('HGET', KEYS[2], '@format') ~= 'session-hash-v2' then return redis.error_reply('VTO_REGISTRY_FORMAT') end
local countRaw = redis.call('HGET', KEYS[2], '@count')
local count = tonumber(countRaw)
if not countRaw or not string.match(countRaw, '^%d+$') or not count or count < 0 or count > 50000
    or redis.call('HLEN', KEYS[2]) ~= count+2 then return redis.error_reply('VTO_REGISTRY_INTEGRITY') end
local now = tonumber(redis.call('TIME')[1])
local op, target, source = ARGV[3], ARGV[4], ARGV[5]
local lifetime = tonumber(ARGV[8])
if not lifetime or lifetime < 1 or lifetime > 31536000 or lifetime ~= math.floor(lifetime) then return redis.error_reply('VTO_LIFETIME') end
local function valid(id) return type(id) == 'string' and #id == 64 and string.match(id, '^[a-f0-9]+$') end
if not valid(target) or (source ~= '' and not valid(source)) then return redis.error_reply('VTO_ID') end
local loaded = {}
local function get(id)
    if loaded[id] == nil then
        local raw = redis.call('HGET', KEYS[2], 's:'..id)
        if not raw then loaded[id] = false
        elseif raw == 'r' then loaded[id] = 'revoked'
        else
            local root, expires = string.match(raw, '^a|([a-f0-9]+)|(%d+)$')
            local deadline = tonumber(expires)
            if not valid(root) or not deadline or deadline < 1 or deadline ~= math.floor(deadline) then error('VTO_REGISTRY_STATE') end
            loaded[id] = {root=root, expires=deadline}
        end
    end
    return loaded[id] or nil
end
local function active(id)
    local entry = get(id)
    if not entry or entry == 'revoked' then return false end
    local root = get(entry.root)
    if not root then error('VTO_REGISTRY_ROOT_MISSING') end
    return root ~= 'revoked' and root.root == entry.root and root.expires > now and entry.expires > now
end
local status = get(target)
if op == 'read' then
    if active(target) then return {1,0} end
    if not status and ARGV[6] == '1' then
        if count >= 50000 then return redis.error_reply('VTO_REGISTRY_CAPACITY') end
        redis.call('HSET', KEYS[2], 's:'..target, 'r', '@count', tostring(count+1))
        return {0,1}
    end
    return {0, status and 1 or 0}
end
local changes, added = {}, 0
if op == 'revoke' then
    if status and status ~= 'revoked' then
        local root = get(status.root)
        if not root or (root ~= 'revoked' and root.root ~= status.root) then return redis.error_reply('VTO_REGISTRY_ROOT') end
        changes[status.root] = 'r'
    end
    changes[target] = 'r'
    if not status then added = 1 end
elseif op == 'write' then
    if status == 'revoked' then return {0} end
    if status and not active(target) then return {0} end
    local rootId = status and status.root or target
    if ARGV[7] ~= '1' and source ~= '' and get(source) then
        if not active(source) then return {0} end
        if not status then rootId = get(source).root end
    end
    local root = get(rootId)
    if rootId ~= target and (not root or root == 'revoked' or root.root ~= rootId) then return redis.error_reply('VTO_REGISTRY_ROOT') end
    local expires = now+lifetime
    changes[target] = 'a|'..rootId..'|'..tostring(expires)
    changes[rootId] = 'a|'..rootId..'|'..tostring(expires)
    if not status then added = 1 end
else return redis.error_reply('VTO_OPERATION') end
if count+added > 50000 then return redis.error_reply('VTO_REGISTRY_CAPACITY') end
local writes = {}
for id,value in pairs(changes) do writes[#writes+1] = 's:'..id; writes[#writes+1] = value end
writes[#writes+1] = '@count'; writes[#writes+1] = tostring(count+added)
redis.call('HSET', KEYS[2], unpack(writes))
return {1}
