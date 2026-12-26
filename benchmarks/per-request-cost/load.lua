-- wrk script: GET BENCH_PATH until each thread got REQS_PER_THREAD responses.
-- BENCH_HEADERS=1 adds 20 request headers and a Cookie header with 5 cookies.
local path = os.getenv("BENCH_PATH") or "/"
local limit = tonumber(os.getenv("REQS_PER_THREAD") or "1000")
local count = 0

if os.getenv("BENCH_HEADERS") == "1" then
   wrk.headers["Accept"] = "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"
   wrk.headers["Accept-Encoding"] = "gzip, deflate, br, zstd"
   wrk.headers["Accept-Language"] = "en-US,en;q=0.9,pt-BR;q=0.8"
   wrk.headers["Cache-Control"] = "no-cache"
   wrk.headers["Pragma"] = "no-cache"
   wrk.headers["User-Agent"] = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0 Safari/537.36"
   wrk.headers["Referer"] = "https://example.com/dashboard/orders?page=2"
   wrk.headers["Origin"] = "https://example.com"
   wrk.headers["Sec-Fetch-Dest"] = "document"
   wrk.headers["Sec-Fetch-Mode"] = "navigate"
   wrk.headers["Sec-Fetch-Site"] = "same-origin"
   wrk.headers["Sec-Fetch-User"] = "?1"
   wrk.headers["Sec-Ch-Ua"] = "\"Chromium\";v=\"141\", \"Not?A_Brand\";v=\"8\""
   wrk.headers["Sec-Ch-Ua-Mobile"] = "?0"
   wrk.headers["Sec-Ch-Ua-Platform"] = "\"Linux\""
   wrk.headers["Upgrade-Insecure-Requests"] = "1"
   wrk.headers["X-Forwarded-For"] = "203.0.113.7"
   wrk.headers["X-Forwarded-Proto"] = "https"
   wrk.headers["X-Request-Id"] = "5b1f7c1e-2a4d-4e8b-9c3a-7d6e5f4a3b21"
   wrk.headers["Cookie"] = "session=3f9a1c7e5b2d8f4a6c0e9b1d7f3a5c8e; theme=dark; locale=en_US; cart=7; consent=analytics%3D0%26ads%3D0"
end

response = function(status, headers, body)
   count = count + 1
   if count >= limit then
      wrk.thread:stop()
   end
end
