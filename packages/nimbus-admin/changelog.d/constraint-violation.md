### Fixed

- A save the database refuses (a duplicate on a unique index, a foreign key to a missing row,
  null in a `NOT NULL` column, a `CHECK`) answered 500 and the Vue app showed "Internal Server
  Error" (push-in/pam-team#1448). It is now a 422 with the panel's `conflict` message under
  `errors._`, about the record rather than a field, and the Vue app shows it on the form. The
  body carries no SQL, table, constraint or value; the driver's message is logged as a
  `warning`. Files uploaded for that save are still deleted.
