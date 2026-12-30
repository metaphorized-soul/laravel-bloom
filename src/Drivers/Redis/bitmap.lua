-- One scope hash. Each mutating path ends with exactly one HSET or HDEL.
local key, op, name, expected, revision = KEYS[1], ARGV[1], ARGV[2], ARGV[3], ARGV[4]
local call, sha = redis.call, redis.sha1hex
local pageSize, maxBytes, slots = 4096, 2097152, 128
local corrupt = {}
local function requireValid(ok)
    if not ok then error(corrupt) end
end
-- Redis 7.2 lacks hash-field deadlines. Never treat an ACL error as absence.
local function persistent(id)
    if redis.REDIS_VERSION_NUM >= 0x070400 then
        requireValid(call('HPTTL',key,'FIELDS',1,id)[1]==-1)
    end
end
local function field(id, limit)
    local len = call('HSTRLEN',key,id)
    requireValid(len <= limit)
    local raw = call('HGET',key,id)
    if not raw then return nil end
    persistent(id)
    requireValid(len > 40)
    local value = raw:sub(41)
    requireValid(raw:sub(1,40) == sha(key..'\0'..id..'\0'..value))
    return value
end
local function seal(id,value)
    return sha(key..'\0'..id..'\0'..value)..value
end
local function shape(body)
    local bits,k,bytes = body:match('|(%d+)|(%d+)|(%d+)$')
    bits,k,bytes = tonumber(bits),tonumber(k),tonumber(bytes)
    requireValid(bytes and bytes >= 1 and bytes <= maxBytes and math.ceil(bits/8)==bytes and k>=1 and k<=64)
    return {body=body,bytes=bytes,bits=bits,k=k,count=math.ceil(bytes/pageSize)}
end
local function head(n)
    local value = field('m:'..n,640)
    if not value then return nil end
    local body,rev,slot = value:match('^(.+)|([a-f0-9]+)|(%d+)$')
    requireValid(body and #rev==32 and tonumber(slot)<slots and tostring(tonumber(slot))==slot)
    local h = shape(body)
    h.rev,h.slot = rev,slot
    return h
end
local function metadata(h,rev,slot)
    requireValid(#rev==32 and rev:match('^[a-f0-9]+$'))
    return seal('m:'..name,h.body..'|'..rev..'|'..slot)
end
local function identity(h,n)
    local scope,owner,generation=h.body:match('^[^|]+|([^|]+)|([^|]+)|([a-f0-9]+)|')
    requireValid(scope==ARGV[9] and owner==n and #generation==32 and n:match('^[a-zA-Z0-9][a-zA-Z0-9_-]*$'))
end
local function catalogue(strict)
    local list,free,total = {},nil,0
    for i=0,slots-1 do
        local n = field('s:'..i,104)
        if n then
            local h=head(n)
            requireValid(h and h.slot==tostring(i))
            total=total+2+h.count
            identity(h,n)
            if strict then
                for j=0,h.count-1 do
                    local id='p:'..n..':'..j
                    requireValid(call('HEXISTS',key,id)==1)
                    persistent(id)
                end
            end
            list[#list+1]=h.body..h.rev
        elseif not free then free=tostring(i) end
    end
    requireValid(call('HLEN',key)==total)
    return list,free
end
local function pageId(i) return 'p:'..name..':'..i end
local function packPage(h,i,data)
    return sha(h.body..'\0'..i..'\0'..data)..data
end
local function validatePage(h,i,data)
    requireValid(#data==math.min(pageSize,h.bytes-i*pageSize))
    if i==h.count-1 then
        requireValid(data:byte(-1) % (2^((8-h.bits%8)%8))==0)
    end
end
local function page(h,i)
    local id=pageId(i)
    local size=call('HSTRLEN',key,id)
    requireValid(size>40 and size<=pageSize+40)
    local raw=call('HGET',key,id)
    persistent(id)
    requireValid(raw)
    local data=raw:sub(41)
    validatePage(h,i,data)
    requireValid(raw==packPage(h,i,data))
    return data
end
local function publish(h,slot)
    identity(h,name)
    if op=='create' then
        for i=0,h.count-1 do
            requireValid(call('HEXISTS',key,pageId(i))==0)
        end
    end
    local data=ARGV[7]
    requireValid(#data==0 or #data==h.bytes)
    local args={'m:'..name,metadata(h,ARGV[6],slot),'s:'..slot,seal('s:'..slot,name)}
    for i=0,h.count-1 do
        local start=i*pageSize
        local part
        if #data==0 then part=string.rep('\0',math.min(pageSize,h.bytes-start))
        else part=data:sub(start+1,start+pageSize) end
        validatePage(h,i,part)
        args[#args+1]=pageId(i)
        args[#args+1]=packPage(h,i,part)
    end
    local reply={'ok',h.body,ARGV[6]}
    call('HSET',key,unpack(args))
    return reply
end
local function batch(h)
    local positions=ARGV[5]
    local step=h.k*4
    requireValid(#positions>0 and #positions<=8192 and #positions%step==0)
    local pages,dirty,results={},{},{}
    for start=1,#positions,step do
        local changed,present=false,true
        for j=start,start+step-1,4 do
            local a,b,c,d=positions:byte(j,j+3)
            local pos=((a*256+b)*256+c)*256+d
            requireValid(pos<h.bits)
            local i=math.floor(pos/32768)
            local data=pages[i] or page(h,i)
            local offset=math.floor(pos/8)%pageSize+1
            local mask=2^(7-pos%8)
            local byte=data:byte(offset)
            if bit.band(byte,mask)==0 then
                present=false
                if op=='add' then
                    data=data:sub(1,offset-1)..string.char(byte+mask)..data:sub(offset+1)
                    dirty[i],changed=true,true
                end
            end
            pages[i]=data
        end
        results[#results+1]=((op=='add' and changed) or (op=='check' and present)) and '1' or '0'
    end
    local reply={'ok',table.concat(results)}
    if op=='add' then
        local args={'m:'..name,metadata(h,revision,h.slot)}
        for i in pairs(dirty) do
            args[#args+1]=pageId(i)
            args[#args+1]=packPage(h,i,pages[i])
        end
        call('HSET',key,unpack(args))
    end
    return reply
end
local function run()
    if not call('INFO','replication'):find('\nrole:master\r\n',1,true) then return {'primary'} end
    local ttl=call('PTTL',key)
    requireValid(ttl==-1 or ttl==-2)
    if op=='names' or op=='scope' then
        local list=catalogue(op=='scope')
        return {'ok',unpack(list)}
    end
    local h=head(name)
    if not h then
        local list,slot=catalogue(op=='create')
        if op=='create' then
            if not slot or #list>=tonumber(ARGV[8]) then return {'limit'} end
            return publish(shape(ARGV[5]),slot)
        end
        if op=='replace' then return {'conflict'} end
        return {expected=='' and 'missing' or 'stale'}
    end
    requireValid(field('s:'..h.slot,104)==name)
    if op=='create' or op=='open' then
        catalogue()
        return {'ok',h.body,h.rev,'existing'}
    end
    if expected~=h.body then return {op=='replace' and 'conflict' or 'stale'} end
    if op=='snapshot' then
        catalogue()
        for i=1,h.count-1 do
            local id=pageId(i)
            requireValid(call('HSTRLEN',key,id)==40+math.min(pageSize,h.bytes-i*pageSize))
            persistent(id)
        end
        return {'ok',page(h,0),h.rev}
    end
    if op=='readPages' or op=='writePages' then
        if revision~=h.rev then return {'conflict'} end
        requireValid(#ARGV[5]<=2048 and (h.body:match('^redis%-sbf%-v1:') or h.body:match('^redis%-cbf%-v1:')))
        local reply,args,seen,offset={'ok'},{},{},1
        for id in ARGV[5]:gmatch('%d+') do
            local i=tonumber(id)
            requireValid(i<h.count and not seen[i])
            seen[i]=true
            local before=page(h,i)
            if op=='readPages' then
                reply[#reply+1]=before
            else
                local data=ARGV[7]:sub(offset,offset+#before-1)
                validatePage(h,i,data)
                args[#args+1]=pageId(i)
                args[#args+1]=packPage(h,i,data)
                offset=offset+#before
            end
        end
        if op=='writePages' then
            if h.body:match('^redis%-cbf%-v1:') then
                catalogue()
                for i=0,h.count-1 do
                    local id=pageId(i)
                    requireValid(call('HSTRLEN',key,id)==40+math.min(pageSize,h.bytes-i*pageSize))
                    persistent(id)
                end
            end
            requireValid(seen[0] and offset==#ARGV[7]+1)
            args[#args+1]='m:'..name
            args[#args+1]=metadata(h,ARGV[6],h.slot)
            call('HSET',key,unpack(args))
        end
        return reply
    end
    if op=='info' then return {'ok'} end
    if op=='add' or op=='check' then return batch(h) end
    if op=='replace' and revision~=h.rev then return {'conflict'} end
    catalogue()
    local parts={}
    for i=0,h.count-1 do
        local data=page(h,i)
        if op=='stats' then parts[#parts+1]=data end
    end
    if op=='stats' then
        if h.body:match('^redis%-cbf%-v1:') then return {'ok',table.concat(parts),h.rev} end
        return {'ok',table.concat(parts)}
    end
    if op=='verify' then return {'ok'} end
    if op=='delete' then
        local ids={'m:'..name,'s:'..h.slot}
        for i=0,h.count-1 do ids[#ids+1]=pageId(i) end
        call('HDEL',key,unpack(ids))
        return {'ok'}
    end
    -- Conditional clear consumes no previous bits. The body fence above binds its generation.
    requireValid(op=='replace' or (op=='clear' and (ARGV[7]=='' or (h.body:match('^redis%-sbf%-v1:') or h.body:match('^redis%-cbf%-v1:')))))
    local nextHead=shape(ARGV[5])
    requireValid(nextHead.bits==h.bits and nextHead.k==h.k)
    return publish(nextHead,h.slot)
end
local ok,result=pcall(run)
if ok then return result end
if result==corrupt then return {'corrupt'} end
return redis.error_reply(tostring(result))
