- **Performance:** an idle HTTP/1 keep-alive connection no longer holds a
  16 KiB read buffer and the 13 KiB the server uses while it reads or answers
  a request. 10,000 idle keep-alive connections on a 4-worker server now add
  about 7 MiB of memory instead of 174 MiB, and that memory is returned after
  they close.
