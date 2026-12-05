-- wrk request mix for the soak: text, JSON, POST echo, async sleep 1 ms, stream.
local mix = {
    wrk.format("GET", "/text"),
    wrk.format("GET", "/json"),
    wrk.format("POST", "/echo", {["Content-Type"] = "text/plain"}, string.rep("soak-body-", 20)),
    wrk.format("GET", "/sleep?ms=1"),
    wrk.format("GET", "/stream?n=4&kb=1"),
}
local i = 0
request = function()
    i = i + 1
    return mix[(i % #mix) + 1]
end
