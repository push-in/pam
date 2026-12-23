- Building the runtime from source rides out a download host that refuses
  connections or fails DNS for a while: every pinned source retries any error
  for up to five minutes before its fallback URL, and OpenLDAP gets a fallback
  mirror from openldap.org's list. `curl --retry 3` gave up at once on a
  refused connection, which failed a build of the release targets when
  www.openldap.org went down.
