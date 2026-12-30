-- The catalogue is the only publication pointer. All keys share a slot.
local cat,a,b,stage,lease,payload,destination=unpack(KEYS)
local op,name,expected,fence,nextBody,nonce,limit=unpack(ARGV,1,7)
local call=redis.call
local broken={}
local function valid(ok)
    if not ok then error(broken) end
end
local function seal(field,value)
    return redis.sha1hex(cat..'\0'..field..'\0'..value)..value
end
local function read(field)
    valid(call('HSTRLEN',cat,field)<=400)
    local raw=call('HGET',cat,field)
    if not raw then return nil end
    if redis.REDIS_VERSION_NUM>=0x070400 then
        valid(call('HPTTL',cat,'FIELDS',1,field)[1]==-1)
    end
    local value=raw:sub(41)
    valid(raw==seal(field,value))
    return value
end
local function parse(body,owner)
    local n,id,cap,rate,growth=body:match('^redisbloom%-v1|typed%-v1|([%w_-]+)|([a-f0-9]+)|(%d+)|([^|]+)|(%d+)$')
    valid(n==owner and #id==32 and #n<=64 and n:match('^%w'))
    valid(tonumber(cap)>0 and tonumber(cap)<=10000000 and tonumber(rate)>=1e-9 and tonumber(rate)<=0.5 and tonumber(growth)<=8)
    return {body=body,id=id,cap=cap,rate=rate,growth=growth}
end
local function head(n)
    local raw=read('m:'..n)
    if not raw then return nil end
    local body,bank,rev,slot=raw:match('^(.+)|([ab])|([a-f0-9]+)|(%d+)$')
    valid(body and #rev==32 and tonumber(slot)<128 and tostring(tonumber(slot))==slot)
    local h=parse(body,n)
    h.bank,h.rev,h.slot=bank,rev,slot
    return h
end
local function catalogue()
    local names,free={},nil
    for i=0,127 do
        local n=read('s:'..i)
        if n then
            local h=head(n)
            valid(h and h.slot==tostring(i))
            names[#names+1]=n
        elseif not free then free=tostring(i) end
    end
    valid(call('HLEN',cat)==2*#names)
    return names,free
end
local function inspect(key,h)
    valid(call('TYPE',key).ok=='MBbloom--')
    local v=call('BF.INFO',key)
    valid(type(v)=='table' and #v==10)
    local labels={'Capacity','Size','Number of filters','Number of items inserted','Expansion rate'}
    for i,label in ipairs(labels) do
        local field=v[i*2-1]
        valid((type(field)=='table' and field.ok or field)==label)
    end
    valid(type(v[2])=='number' and v[2]>=tonumber(h.cap) and v[4]>0 and v[6]>=1 and v[8]>=0 and v[8]<=v[2])
    valid((v[10] or 0)==tonumber(h.growth))
    if h.growth=='0' then valid(v[6]==1 and v[2]==tonumber(h.cap)) end
    return {'ok',h.body,h.rev or '',tostring(v[2]),tostring(v[4]),tostring(v[6]),tostring(v[8])}
end
local function reserve(key,h)
    valid(call('EXISTS',key)==0)
    local mode=h.growth=='0' and {'NONSCALING'} or {'EXPANSION',h.growth}
    local result=call('BF.RESERVE',key,h.rate,h.cap,unpack(mode))
    valid(result.ok=='OK')
end
-- Track only keys proved absent inside this invocation.
local claimed,preparing,previous,retired,replacement
local function deletable(x,y)
    if not redis.acl_check_cmd('DEL',x,y) or not redis.acl_check_cmd('GET',x)
        or not redis.acl_check_cmd('GET',y) then error('acl') end
end
local function claim(bank,h)
    valid(destination==cat..':'..name..':data:'..h.id)
    valid(call('EXISTS',bank,destination)==0)
    deletable(bank,destination)
    claimed=bank
    valid(call('SET',bank,h.body,'NX').ok=='OK')
end
local function record(h)
    local id='m:'..name
    return seal(id,h.body..'|'..h.bank..'|'..h.rev..'|'..h.slot)
end
local function publish(h)
    local slot='s:'..h.slot
    replacement=record(h)
    call('HSET',cat,slot,seal(slot,name),'m:'..name,record(h))
end
-- Scripts use RESP2. Only explicit capacity messages are terminal full replies.
local function normalize(values,write,count)
    if values.err then
        if not write then error(values.err) end
        values={values}
    end
    local flags={}
    for i=1,count do
        local v=values[i]
        if v~=0 and v~=1 then
            local msg=type(v)=='table' and (v.err or v.ok) or v
            if write and type(msg)=='string' then
                msg=msg:lower():gsub('^err ','')
                if msg=='non scaling filter is full' or msg=='filter is full' or msg=='filter full' then
                    return {'full'}
                end
                return {'partial'}
            end
            valid(false)
        end
        flags[i]=tostring(v)
    end
    valid(#values==count)
    return {'ok',table.concat(flags)}
end
local function batch(key,write)
    valid(#ARGV>=8 and #ARGV<=519)
    local values
    if write then values=redis.pcall('BF.INSERT',key,'NOCREATE','ITEMS',unpack(ARGV,8))
    else values=call('BF.MEXISTS',key,unpack(ARGV,8)) end
    return normalize(values,write,#ARGV-7)
end
local function run()
    if not call('INFO','replication'):find('\nrole:master\r\n',1,true) then return {'primary'} end
    if op=='probe' then
        local commands=call('COMMAND','INFO','BF.RESERVE','BF.INSERT','BF.MEXISTS','BF.INFO')
        for i=1,4 do if not commands[i] then return {'unsupported'} end end
        if not redis.acl_check_cmd('BF.INFO',payload)
            or not redis.acl_check_cmd('BF.MEXISTS',payload,'probe')
            or not redis.acl_check_cmd('BF.RESERVE',destination,'0.001','10')
            or not redis.acl_check_cmd('BF.INSERT',payload,'NOCREATE','ITEMS','probe') then
            return {'denied'}
        end
        return {'ok'}
    end
    valid(call('PTTL',cat)<0)
    if op=='names' then
        local list=catalogue()
        return {'ok',unpack(list)}
    end
    local h=head(name)
    if not h then
        local list,slot=catalogue()
        valid(call('EXISTS',a,b)==0)
        if op=='create' and expected=='' then
            if not slot or #list>=tonumber(limit) then return {'limit'} end
            local new=parse(nextBody,name)
            new.bank,new.rev,new.slot='a',nonce,slot
            claim(a,new)
            reserve(destination,new)
            local reply=inspect(destination,new)
            publish(new)
            return reply
        end
        if fence~='' then return {'conflict'} end
        return {expected=='' and 'missing' or 'stale'}
    end
    valid(read('s:'..h.slot)==name)
    if expected~='' and expected~=h.body then return {fence=='' and 'stale' or 'conflict'} end
    if fence~='' and fence~=h.rev then return {'conflict'} end
    local active=h.bank=='a' and a or b
    local spare=h.bank=='a' and b or a
    valid(call('PTTL',active)==-1 and call('STRLEN',active)==#h.body and call('GET',active)==h.body)
    -- A client without a handle first resolves the generation, without writing.
    if expected=='' then return {'resolve',h.body} end
    valid(payload==cat..':'..name..':data:'..h.id and call('PTTL',payload)==-1)
    local info=inspect(payload,h)
    if op=='open' then return info end
    if op=='create' then info[8]='existing'; return info end
    if op=='check' then return batch(payload,false) end
    if op=='add' then
        -- Fence first, even for duplicates, partial writes and failed inserts.
        h.rev=nonce
        call('HSET',cat,'m:'..name,record(h))
        return batch(payload,true)
    end
    catalogue()
    valid(call('EXISTS',spare)==0)
    previous=record(h)
    if op=='delete' or op=='clear' or op=='commit' then
        deletable(active,payload)
        retired=active
    end
    if op=='delete' then
        call('HDEL',cat,'m:'..name,'s:'..h.slot)
        call('DEL',active,payload)
        return {'ok'}
    end
    local new=parse(nextBody,name)
    valid(new.cap==h.cap and new.rate==h.rate and new.growth==h.growth)
    new.bank,new.rev,new.slot=h.bank=='a' and 'b' or 'a',nonce,h.slot
    if op=='begin' then
        if call('EXISTS',stage,lease)~=0 then return {'conflict'} end
        deletable(stage,lease)
        preparing=true
        call('SET',lease,nextBody,'PX',300000)
        reserve(stage,new)
        valid(call('PEXPIRE',stage,300000)==1)
        return {'ok'}
    end
    if op=='clear' then
        claim(spare,new)
        reserve(destination,new)
    else
        local ttl=call('PTTL',lease)
        if ttl<=0 or call('PTTL',stage)~=ttl or call('STRLEN',lease)~=#nextBody or call('GET',lease)~=nextBody then return {'conflict'} end
        inspect(stage,new)
        if op=='fill' then
            local reply=batch(stage,true)
            if reply[1]=='ok' then
                valid(call('PEXPIRE',lease,300000)==1 and call('PEXPIRE',stage,300000)==1)
            end
            return reply
        end
        valid(op=='commit')
        claim(spare,new)
        valid(call('RENAMENX',stage,destination)==1)
        valid(call('PERSIST',destination)==1)
    end
    valid(call('PTTL',destination)==-1)
    inspect(destination,new)
    publish(new)
    call('DEL',active,payload)
    if op=='commit' then call('DEL',lease) end
    return {'ok'}
end
local ok,result=pcall(run)
if ok then return result end
-- Redis does not roll back writes. Re-read the publication pointer before
-- compensating. A lost client reply never triggers a second cleanup script.
local current=redis.pcall('HGET',cat,'m:'..name)
if preparing and current==previous and redis.pcall('GET',lease)==nextBody then
    redis.pcall('DEL',stage,lease)
elseif claimed and current==(previous or false) and redis.pcall('GET',claimed)==nextBody then
    redis.pcall('DEL',claimed,destination)
elseif retired and ((replacement and current==replacement) or (op=='delete' and current==false)) then
    redis.pcall('DEL',retired,payload)
    if op=='commit' and redis.pcall('GET',lease)==nextBody then redis.pcall('DEL',lease) end
end
if result==broken then return {'corrupt'} end
local message=tostring(result):lower()
if message:find('acl',1,true) or message:find('noperm',1,true) then return {'denied'} end
if message:find('wrongtype',1,true) then return {'corrupt'} end
if message:find('unknown',1,true) then return {'unsupported'} end
return {'failure'}
