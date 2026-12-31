-- wrk: writes PIPELINE requests at once on every connection (the HTTP/1.1
-- pipelining of the TechEmpower plaintext test), each a GET of the URL.
-- The batch is built in init(), after wrk has set the Host header.
local depth = tonumber(os.getenv("PIPELINE") or "1")
local batch

init = function(args)
    local requests = {}
    for i = 1, depth do
        requests[i] = wrk.format()
    end
    batch = table.concat(requests)
end

request = function()
    return batch
end
