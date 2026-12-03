/* prctl subset (macOS): see c/src/darwin/compat.h. PR_SET_PDEATHSIG is
 * emulated with a kqueue NOTE_EXIT watcher thread; anything else fails with
 * EINVAL (PR_SET_CHILD_SUBREAPER has no Darwin equivalent). */
#ifndef PAMC_DARWIN_SYS_PRCTL_H
#define PAMC_DARWIN_SYS_PRCTL_H

#define PR_SET_PDEATHSIG 1
#define PR_SET_NAME 15
#define PR_SET_CHILD_SUBREAPER 36

int prctl(int option, ...);

#endif
