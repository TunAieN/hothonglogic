-- Permanent entries; no TTL. Offline epoch rotation is the only registry GC.
-- Missing registry/readiness/server restart fails closed in the common guard.
local raw = redis.call('GET', KEYS[2])
if not raw then return redis.error_reply('VTO_REGISTRY_MISSING') end
local registry = cjson.decode(raw)
if type(registry) ~= 'table' then return redis.error_reply('VTO_REGISTRY') end
local now = tonumber(redis.call('TIME')[1])
local lifetime = tonumber(ARGV[8])
if not lifetime or lifetime < 1 or lifetime > 31536000 then return redis.error_reply('VTO_LIFETIME') end
local count = 0
for k,v in pairs(registry) do
    count = count + 1
    if type(k) ~= 'string' or #k ~= 64 or count > 50000 then
        return redis.error_reply('VTO_REGISTRY_STATE')
    end
    if v ~= 'revoked' and (type(v) ~= 'table' or type(v.root) ~= 'string' or #v.root ~= 64
        or type(v.expires) ~= 'number' or v.expires ~= math.floor(v.expires)) then
        return redis.error_reply('VTO_REGISTRY_STATE')
    end
end
local op, target, source = ARGV[3], ARGV[4], ARGV[5]
if #target ~= 64 then return redis.error_reply('VTO_ID') end
local status = registry[target]
local function active(id)
    local entry = registry[id]
    if not entry or entry == 'revoked' then return false end
    local root = registry[entry.root]
    return root and root ~= 'revoked' and root.root == entry.root and root.expires > now and entry.expires > now
end
if op == 'read' then
    if active(target) then return {1, 0} end
    -- Unknown pre-rollout files are not adopted. A new empty session can get a permit on write.
    if not status and ARGV[6] == '1' then
        if count >= 50000 then return redis.error_reply('VTO_REGISTRY_CAPACITY') end
        registry[target] = 'revoked'
        redis.call('SET', KEYS[2], cjson.encode(registry))
        return {0, 1}
    end
    return {0, status and 1 or 0}
elseif op == 'revoke' then
    if status and status ~= 'revoked' then registry[status.root] = 'revoked' end
    registry[target] = 'revoked'
elseif op == 'write' then
    if status == 'revoked' then return {0} end
    if status and not active(target) then return {0} end
    if ARGV[7] == '1' then
        if not status then registry[target] = {root=target, expires=now+lifetime} end
    elseif source ~= '' and registry[source] then
        if not active(source) then return {0} end
        if not status then registry[target] = {root=registry[source].root, expires=now+lifetime} end
    else
        if not status then registry[target] = {root=target, expires=now+lifetime} end
    end
    registry[target].expires = now+lifetime
    registry[registry[target].root].expires = now+lifetime
else return redis.error_reply('VTO_OPERATION') end
if not status and count >= 50000 then return redis.error_reply('VTO_REGISTRY_CAPACITY') end
local encoded = cjson.encode(registry)
redis.call('SET', KEYS[2], encoded)
return {1}
