- **Fixed:** a connection a draining cluster worker handed to a busy sibling
  right before it exited (a `--max-requests` or
  `--recycle-worker-on-exception` recycle, a reload) was reset without a
  response: the sibling read it only after the sender had left the worker
  table, took it for a descriptor from an unknown process and closed it. A
  worker now stays in the table until the master reuses its slot.
