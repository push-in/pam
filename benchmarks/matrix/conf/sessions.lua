-- wrk script for the /session route: every request carries the cookie of a
-- session run.sh opened before timing, so each one reads and writes an
-- existing session instead of starting a new one.
--
-- BENCH_COOKIES names a file with one "name=value" cookie per line. Thread k
-- of n takes lines k, k+n, k+2n, ... and goes round them, so two threads never
-- send the same session and, with more cookies than connections, two requests
-- of one thread rarely hold the same session lock at once.

local threads = 0

function setup(thread)
    thread:set("index", threads)
    threads = threads + 1
end

function init(args)
    local all = {}
    for line in io.lines(os.getenv("BENCH_COOKIES")) do
        all[#all + 1] = line
    end
    local count = tonumber(os.getenv("BENCH_THREADS"))
    -- built here and not at the top level, where wrk.format() leaves out the Host header
    requests = {}
    for i = index + 1, #all, count do
        requests[#requests + 1] = wrk.format("GET", wrk.path, { Cookie = all[i] })
    end
    if #requests == 0 then
        error("no cookie for thread " .. index)
    end
    next_request = 0
end

function request()
    next_request = next_request % #requests + 1
    return requests[next_request]
end
