/*
 * Tests of the macOS portability layer (src/compat_darwin.c):
 *   make darwin-compat-test        (Darwin only, c/mk/darwin.inc)
 */
#include <assert.h>
#include <dispatch/dispatch.h>
#include <dlfcn.h>
#include <errno.h>
#include <limits.h>
#include <fcntl.h>
#include <mach/mach.h>
#include <poll.h>
#include <pthread.h>
#include <signal.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/epoll.h>
#include <sys/eventfd.h>
#include <sys/time.h>
#include <sys/mman.h>
#include <sys/prctl.h>
#include <sys/random.h>
#include <sys/signalfd.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/un.h>
#include <sys/wait.h>
#include <unistd.h>

static int failures;
#define CHECK(condition)                                                                 \
    do {                                                                                 \
        if (!(condition)) {                                                              \
            fprintf(stderr, "FAIL %s:%d: %s (errno %d %s)\n", __FILE__, __LINE__, #condition, errno, \
                    strerror(errno));                                                    \
            failures++;                                                                  \
        }                                                                                \
    } while (0)

static void test_eventfd(void)
{
    puts("eventfd");
    int fd = eventfd(0, EFD_NONBLOCK | EFD_CLOEXEC);
    CHECK(fd >= 0);
    uint64_t value = 0, one = 1;
    CHECK(read(fd, &value, sizeof value) < 0 && errno == EAGAIN);
    CHECK(write(fd, &one, sizeof one) == 8);
    CHECK(write(fd, &one, sizeof one) == 8);
    struct pollfd p = {fd, POLLIN, 0};
    CHECK(poll(&p, 1, 0) == 1);
    int reads = 0;
    while (read(fd, &value, sizeof value) > 0) {
        reads++;
    }
    CHECK(reads >= 1);
    CHECK(poll(&p, 1, 0) == 0);
    CHECK((fcntl(fd, F_GETFD) & FD_CLOEXEC) != 0);
    close(fd);
}

static void test_epoll(void)
{
    puts("epoll");
    int ep = epoll_create1(EPOLL_CLOEXEC);
    CHECK(ep >= 0);
    int fds[2];
    CHECK(socketpair(AF_UNIX, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0, fds) == 0);
    int marker = 42;
    struct epoll_event event = {.events = EPOLLIN | EPOLLOUT | EPOLLRDHUP, .data.ptr = &marker};
    CHECK(epoll_ctl(ep, EPOLL_CTL_ADD, fds[0], &event) == 0);
    struct epoll_event out[8];
    int n = epoll_wait(ep, out, 8, 100);
    CHECK(n == 1 && out[0].data.ptr == &marker && (out[0].events & EPOLLOUT) && !(out[0].events & EPOLLIN));
    CHECK(write(fds[1], "x", 1) == 1);
    n = epoll_wait(ep, out, 8, 100);
    CHECK(n == 1 && (out[0].events & (EPOLLIN | EPOLLOUT)) == (EPOLLIN | EPOLLOUT));
    /* level triggered: still readable */
    n = epoll_wait(ep, out, 8, 0);
    CHECK(n == 1 && (out[0].events & EPOLLIN));
    /* oneshot: one event, then nothing until MOD */
    event.events = EPOLLIN | EPOLLONESHOT;
    CHECK(epoll_ctl(ep, EPOLL_CTL_MOD, fds[0], &event) == 0);
    CHECK(epoll_wait(ep, out, 8, 100) == 1);
    CHECK(epoll_wait(ep, out, 8, 50) == 0);
    CHECK(epoll_ctl(ep, EPOLL_CTL_MOD, fds[0], &event) == 0);
    CHECK(epoll_wait(ep, out, 8, 100) == 1);
    /* edge triggered: one event per new data */
    event.events = EPOLLIN | EPOLLET;
    CHECK(epoll_ctl(ep, EPOLL_CTL_MOD, fds[0], &event) == 0);
    CHECK(epoll_wait(ep, out, 8, 100) == 1);
    CHECK(epoll_wait(ep, out, 8, 50) == 0);
    CHECK(write(fds[1], "y", 1) == 1);
    CHECK(epoll_wait(ep, out, 8, 100) == 1);
    /* hangup */
    event.events = EPOLLIN | EPOLLRDHUP;
    CHECK(epoll_ctl(ep, EPOLL_CTL_MOD, fds[0], &event) == 0);
    close(fds[1]);
    n = epoll_wait(ep, out, 8, 100);
    CHECK(n == 1 && (out[0].events & EPOLLRDHUP));
    CHECK(epoll_ctl(ep, EPOLL_CTL_DEL, fds[0], NULL) == 0);
    CHECK(epoll_ctl(ep, EPOLL_CTL_DEL, fds[0], NULL) < 0 && errno == ENOENT);
    /* a closed descriptor leaves the set; its number can be added again */
    CHECK(epoll_ctl(ep, EPOLL_CTL_ADD, fds[0], &event) == 0);
    close(fds[0]);
    CHECK(socketpair(AF_UNIX, SOCK_STREAM, 0, fds) == 0);
    CHECK(epoll_ctl(ep, EPOLL_CTL_ADD, fds[0], &event) == 0);
    close(fds[0]);
    close(fds[1]);
    /* eventfd inside epoll */
    int wake = eventfd(0, EFD_NONBLOCK);
    event.events = EPOLLIN;
    CHECK(epoll_ctl(ep, EPOLL_CTL_ADD, wake, &event) == 0);
    uint64_t one = 1;
    CHECK(write(wake, &one, 8) == 8);
    CHECK(epoll_wait(ep, out, 8, 100) == 1);
    close(wake);
    close(ep);
}

static void test_signalfd(void)
{
    puts("signalfd");
    sigset_t mask;
    sigemptyset(&mask);
    sigaddset(&mask, SIGUSR1);
    sigaddset(&mask, SIGCHLD);
    sigprocmask(SIG_BLOCK, &mask, NULL);
    int fd = signalfd(-1, &mask, SFD_NONBLOCK | SFD_CLOEXEC);
    CHECK(fd >= 0);
    kill(getpid(), SIGUSR1);
    pid_t child = fork();
    if (child == 0) {
        _exit(0);
    }
    waitpid(child, NULL, 0);
    struct signalfd_siginfo info[4];
    int usr1 = 0, chld = 0;
    for (int tries = 0; tries < 50 && (usr1 == 0 || chld == 0); tries++) {
        ssize_t got = read(fd, info, sizeof info);
        for (ssize_t i = 0; got > 0 && i < got / (ssize_t) sizeof info[0]; i++) {
            usr1 += info[i].ssi_signo == SIGUSR1;
            chld += info[i].ssi_signo == SIGCHLD;
        }
        usleep(10000);
    }
    CHECK(usr1 == 1);
    CHECK(chld >= 1);
    close(fd);
}

static void test_seqpacket(void)
{
    puts("seqpacket");
    int pair[2];
    CHECK(socketpair(AF_UNIX, SOCK_SEQPACKET | SOCK_CLOEXEC, 0, pair) == 0);
    char big[1500];
    memset(big, 'a', sizeof big);
    CHECK(send(pair[0], big, sizeof big, MSG_NOSIGNAL) == (ssize_t) sizeof big);
    CHECK(send(pair[0], "hi", 2, MSG_NOSIGNAL) == 2);
    char buffer[2000];
    CHECK(recv(pair[1], buffer, sizeof buffer, 0) == (ssize_t) sizeof big);
    CHECK(recv(pair[1], buffer, sizeof buffer, 0) == 2);
    /* a descriptor travels with a message */
    int passed = eventfd(0, 0);
    union {
        char buffer[CMSG_SPACE(sizeof(int))];
        struct cmsghdr align;
    } control;
    struct iovec iov = {"m", 1};
    struct msghdr message = {.msg_iov = &iov, .msg_iovlen = 1, .msg_control = control.buffer, .msg_controllen = sizeof control.buffer};
    struct cmsghdr *cmsg = CMSG_FIRSTHDR(&message);
    cmsg->cmsg_level = SOL_SOCKET;
    cmsg->cmsg_type = SCM_RIGHTS;
    cmsg->cmsg_len = CMSG_LEN(sizeof(int));
    memcpy(CMSG_DATA(cmsg), &passed, sizeof passed);
    CHECK(sendmsg(pair[0], &message, 0) == 1);
    struct msghdr in = {.msg_iov = &(struct iovec) {buffer, sizeof buffer}, .msg_iovlen = 1, .msg_control = control.buffer, .msg_controllen = sizeof control.buffer};
    CHECK(recvmsg(pair[1], &in, MSG_CMSG_CLOEXEC) == 1);
    int received = -1;
    memcpy(&received, CMSG_DATA(CMSG_FIRSTHDR(&in)), sizeof received);
    CHECK(received >= 0 && (fcntl(received, F_GETFD) & FD_CLOEXEC));
    close(received);
    close(passed);
    /* EOF when the peer closes (SEQPACKET semantics) */
    close(pair[0]);
    struct pollfd p = {pair[1], POLLIN, 0};
    int ready = poll(&p, 1, 200);
    CHECK(ready == 1);
    struct msghdr eof = {.msg_iov = &(struct iovec) {buffer, sizeof buffer}, .msg_iovlen = 1};
    CHECK(recvmsg(pair[1], &eof, MSG_DONTWAIT) == 0);
    close(pair[1]);
}

static void test_abstract_and_peercred(void)
{
    puts("abstract_and_peercred");
    int server = socket(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0);
    struct sockaddr_un address = {.sun_family = AF_UNIX};
    int n = snprintf(address.sun_path + 1, sizeof address.sun_path - 1, "pam-test-%d", (int) getpid());
    socklen_t length = (socklen_t) (offsetof(struct sockaddr_un, sun_path) + 1 + (size_t) n);
    CHECK(bind(server, (struct sockaddr *) &address, length) == 0);
    CHECK(listen(server, 4) == 0);
    int client = socket(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0);
    CHECK(connect(client, (struct sockaddr *) &address, length) == 0);
    int accepted = accept4(server, NULL, NULL, SOCK_CLOEXEC | SOCK_NONBLOCK);
    CHECK(accepted >= 0 && (fcntl(accepted, F_GETFL) & O_NONBLOCK));
    struct ucred credentials;
    socklen_t size = sizeof credentials;
    CHECK(getsockopt(accepted, SOL_SOCKET, SO_PEERCRED, &credentials, &size) == 0 && credentials.uid == geteuid()
          && credentials.pid == getpid());
    int family = -1;
    size = sizeof family;
    CHECK(getsockopt(accepted, SOL_SOCKET, SO_DOMAIN, &family, &size) == 0 && family == AF_UNIX);
    int listening = -1;
    size = sizeof listening;
    CHECK(getsockopt(server, SOL_SOCKET, SO_ACCEPTCONN, &listening, &size) == 0 && listening == 1);
    size = sizeof listening;
    CHECK(getsockopt(accepted, SOL_SOCKET, SO_ACCEPTCONN, &listening, &size) == 0 && listening == 0);
    close(client);
    close(accepted);
    close(server);
}

/* Another local user can create /tmp/pam-<euid> first (#1212): the emulated
 * abstract sockets and eventfds live in the per-user temporary directory
 * instead, so a taken /tmp name changes nothing. A wrong mode stands in for
 * another owner: both fail the same check. */
static void test_private_directory_taken(void)
{
    puts("private directory with /tmp/pam-<euid> taken");
    char taken[64];
    snprintf(taken, sizeof taken, "/tmp/pam-%u", (unsigned) geteuid());
    struct stat before;
    bool existed = lstat(taken, &before) == 0;
    CHECK(existed ? S_ISDIR(before.st_mode) : mkdir(taken, 0700) == 0);
    CHECK(chmod(taken, 0777) == 0);

    char user_temp[PATH_MAX];
    size_t got = confstr(_CS_DARWIN_USER_TEMP_DIR, user_temp, sizeof user_temp);
    CHECK(got > 1 && got <= sizeof user_temp);
    char expected[PATH_MAX + 32];
    snprintf(expected, sizeof expected, "%spam-%u", user_temp, (unsigned) geteuid());

    /* a long $TMPDIR changes nothing either: confstr comes first */
    char *saved_tmpdir = getenv("TMPDIR") != NULL ? strdup(getenv("TMPDIR")) : NULL;
    char long_tmpdir[200];
    memset(long_tmpdir, 'x', sizeof long_tmpdir - 1);
    long_tmpdir[0] = '/';
    long_tmpdir[sizeof long_tmpdir - 1] = '\0';
    CHECK(setenv("TMPDIR", long_tmpdir, 1) == 0);

    int server = socket(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0);
    struct sockaddr_un address = {.sun_family = AF_UNIX};
    int n = snprintf(address.sun_path + 1, sizeof address.sun_path - 1, "pam-private-%d", (int) getpid());
    socklen_t length = (socklen_t) (offsetof(struct sockaddr_un, sun_path) + 1 + (size_t) n);
    CHECK(bind(server, (struct sockaddr *) &address, length) == 0);
    CHECK(listen(server, 4) == 0);
    char file[PATH_MAX + 64];
    snprintf(file, sizeof file, "%s/@%s", expected, address.sun_path + 1);
    struct stat info;
    CHECK(lstat(file, &info) == 0 && S_ISSOCK(info.st_mode));
    CHECK(lstat(expected, &info) == 0 && info.st_uid == geteuid() && (info.st_mode & 0777) == 0700);

    /* another process of the cluster reaches it (worker balancing, shared
     * tables): it computes the same directory */
    pid_t child = fork();
    if (child == 0) {
        int client = socket(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0);
        _exit(connect(client, (struct sockaddr *) &address, length) == 0 && write(client, "k", 1) == 1 ? 0 : 1);
    }
    CHECK(child > 0);
    int accepted = accept(server, NULL, NULL);
    char byte = 0;
    CHECK(accepted >= 0 && read(accepted, &byte, 1) == 1 && byte == 'k');
    int status = -1;
    CHECK(waitpid(child, &status, 0) == child && WIFEXITED(status) && WEXITSTATUS(status) == 0);
    close(accepted);
    close(server);

    /* eventfd keeps its FIFO, not the loopback socket fallback */
    int event = eventfd(0, EFD_CLOEXEC);
    CHECK(event >= 0 && fstat(event, &info) == 0 && S_ISFIFO(info.st_mode));
    close(event);

    if (saved_tmpdir != NULL) {
        setenv("TMPDIR", saved_tmpdir, 1);
        free(saved_tmpdir);
    } else {
        unsetenv("TMPDIR");
    }
    if (existed) {
        CHECK(chmod(taken, before.st_mode & 07777) == 0);
    } else {
        CHECK(rmdir(taken) == 0);
    }
}

/* One candidate: refused when the socket file of a hashed name would not fit
 * in sun_path (never truncated), when the base is relative, and when the
 * directory has a wrong mode or is a symbolic link. */
static void test_private_directory_candidate(void)
{
    puts("private directory candidate");
    char out[sizeof(((struct sockaddr_un *) 0)->sun_path)];
    char suffix[32];
    int suffix_length = snprintf(suffix, sizeof suffix, "/pam-%u", (unsigned) geteuid());
    /* the longest base that fits: <base>/pam-<euid> + "/@" + 17-byte hash + NUL = sizeof sun_path */
    size_t fits = sizeof out - sizeof "/@h0123456789abcdef" - (size_t) suffix_length;
    char base[sizeof out + 1];
    int prefix = snprintf(base, sizeof base, "/tmp/pam-test-%d-", (int) getpid());
    memset(base + prefix, 'b', fits - (size_t) prefix);
    base[fits] = '\0';
    CHECK(strlen(base) == fits && mkdir(base, 0700) == 0);
    CHECK(pamc_compat_private_directory_in(base, out, sizeof out));
    CHECK(strlen(out) + sizeof "/@h0123456789abcdef" == sizeof out);
    char hashed[sizeof out + 32];
    CHECK(snprintf(hashed, sizeof hashed, "%s/@h0123456789abcdef", out) == (int) sizeof out - 1);
    CHECK(rmdir(out) == 0);

    base[fits] = 'b';
    base[fits + 1] = '\0';
    CHECK(mkdir(base, 0700) == 0);
    errno = 0;
    CHECK(!pamc_compat_private_directory_in(base, out, sizeof out) && errno == ENAMETOOLONG);
    char created[sizeof base + 32];
    snprintf(created, sizeof created, "%s%s", base, suffix);
    struct stat info;
    CHECK(lstat(created, &info) != 0 && errno == ENOENT);
    CHECK(rmdir(base) == 0);
    base[fits] = '\0';

    errno = 0;
    CHECK(!pamc_compat_private_directory_in("tmp", out, sizeof out) && errno == EINVAL);
    errno = 0;
    CHECK(!pamc_compat_private_directory_in("", out, sizeof out) && errno == EINVAL);

    char slashes[sizeof base + 8];
    snprintf(slashes, sizeof slashes, "%s///", base);
    CHECK(pamc_compat_private_directory_in(slashes, out, sizeof out));
    CHECK(strncmp(out, base, strlen(base)) == 0 && strcmp(out + strlen(base), suffix) == 0);

    CHECK(chmod(out, 0750) == 0);
    errno = 0;
    CHECK(!pamc_compat_private_directory_in(base, out, sizeof out) && errno == EACCES);
    char own[sizeof base + 32];
    snprintf(own, sizeof own, "%s%s", base, suffix);
    CHECK(rmdir(own) == 0);

    char target[sizeof base + 32];
    snprintf(target, sizeof target, "%s/real", base);
    CHECK(mkdir(target, 0700) == 0 && symlink(target, own) == 0);
    errno = 0;
    CHECK(!pamc_compat_private_directory_in(base, out, sizeof out) && errno == EACCES);
    CHECK(unlink(own) == 0 && rmdir(target) == 0 && rmdir(base) == 0);
}

static void test_memfd(void)
{
    puts("memfd");
    int fd = memfd_create("pam-table:test", MFD_CLOEXEC);
    CHECK(fd >= 0);
    CHECK(ftruncate(fd, 65536) == 0);
    char *map = mmap(NULL, 65536, PROT_READ | PROT_WRITE, MAP_SHARED, fd, 0);
    CHECK(map != MAP_FAILED);
    pid_t child = fork();
    if (child == 0) {
        map[100] = 'z';
        _exit(0);
    }
    waitpid(child, NULL, 0);
    CHECK(map[100] == 'z');
    munmap(map, 65536);
    close(fd);
}

static void test_proc(void)
{
    puts("proc");
    char path[1024];
    ssize_t n = readlink("/proc/self/exe", path, sizeof path - 1);
    CHECK(n > 0);
    if (n > 0) {
        path[n] = '\0';
        CHECK(path[0] == '/' && strstr(path, "darwin_compat_test") != NULL);
    }
    FILE *status = fopen("/proc/self/status", "re");
    CHECK(status != NULL);
    long threads = -1;
    char line[256];
    while (status != NULL && fgets(line, sizeof line, status) != NULL) {
        if (strncmp(line, "Threads:", 8) == 0) {
            threads = strtol(line + 8, NULL, 10);
        }
    }
    if (status != NULL) {
        fclose(status);
    }
    CHECK(threads == 1);
    FILE *statm = fopen("/proc/self/statm", "re");
    unsigned long long size = 0, resident = 0;
    CHECK(statm != NULL && fscanf(statm, "%llu %llu", &size, &resident) == 2 && resident > 0);
    if (statm != NULL) {
        fclose(statm);
    }
    char stat_path[64];
    snprintf(stat_path, sizeof stat_path, "/proc/%d/stat", (int) getpid());
    int fd = open(stat_path, O_RDONLY | O_CLOEXEC);
    CHECK(fd >= 0);
    char buffer[512];
    ssize_t got = fd >= 0 ? read(fd, buffer, sizeof buffer - 1) : -1;
    CHECK(got > 0);
    if (fd >= 0) {
        close(fd);
    }
    if (got > 0) {
        /* field 22 (starttime) is the 20th after "(comm) ", and non-zero */
        buffer[got] = '\0';
        char *field = strstr(buffer, ") ");
        for (int i = 0; field != NULL && i < 20; i++) {
            field = strchr(field + 1, ' ');
        }
        CHECK(field != NULL && strtoull(field + 1, NULL, 10) > 0);
    }
    int file = open("/etc/hosts", O_RDONLY);
    snprintf(stat_path, sizeof stat_path, "/proc/self/fd/%d", file);
    int fresh = open(stat_path, O_RDONLY | O_CLOEXEC);
    CHECK(fresh >= 0 && fresh != file);
    lseek(file, 3, SEEK_SET);
    CHECK(lseek(fresh, 0, SEEK_CUR) == 0); /* its own open file description */
    close(fresh);
    DIR *directory = opendir("/proc/self/fd");
    CHECK(directory != NULL);
    int seen = 0;
    struct dirent *entry;
    while (directory != NULL && (entry = readdir(directory)) != NULL) {
        seen += atoi(entry->d_name) == file;
    }
    if (directory != NULL) {
        closedir(directory);
    }
    CHECK(seen == 1);
    close(file);
    unsigned char random_bytes[600];
    CHECK(getrandom(random_bytes, sizeof random_bytes, 0) == (ssize_t) sizeof random_bytes);
    CHECK(socket(AF_INET, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0) >= 0);
}

static void test_pdeathsig(void)
{
    puts("pdeathsig");
    int report[2];
    CHECK(pipe(report) == 0);
    pid_t middle = fork();
    if (middle == 0) {
        pid_t child = fork();
        if (child == 0) {
            CHECK(prctl(PR_SET_PDEATHSIG, SIGKILL) == 0);
            /* the watcher thread is not counted (zygotes check Threads: 1) */
            FILE *status = fopen("/proc/self/status", "r");
            char line[128];
            long threads = -1;
            while (status != NULL && fgets(line, sizeof line, status) != NULL) {
                if (strncmp(line, "Threads:", 8) == 0) {
                    threads = strtol(line + 8, NULL, 10);
                }
            }
            if (status) {
                fclose(status);
            }
            char c = threads == 1 ? 'r' : 't';
            pid_t self = getpid();
            ssize_t ignored = write(report[1], &c, 1);
            ignored = write(report[1], &self, sizeof self);
            (void) ignored;
            for (;;) {
                pause();
            }
        }
        usleep(300000);
        _exit(0);
    }
    char c = 0;
    pid_t grandchild = 0;
    CHECK(read(report[0], &c, 1) == 1 && c == 'r');
    CHECK(read(report[0], &grandchild, sizeof grandchild) == sizeof grandchild);
    waitpid(middle, NULL, 0);
    usleep(300000);
    CHECK(grandchild > 0 && kill(grandchild, 0) != 0 && errno == ESRCH);
}

/* Threads: of /proc/self/status, looked at again for up to 200 ms while it
 * reads more than 1, as the zygotes do before fork(2) (prefork.c). */
static long zygote_threads(void)
{
    long threads = -1;
    for (int attempt = 0; attempt <= 40; attempt++) {
        if (attempt > 0) {
            usleep(5000);
        }
        FILE *status = fopen("/proc/self/status", "re");
        char line[256];
        threads = -1;
        while (status != NULL && fgets(line, sizeof line, status) != NULL) {
            if (strncmp(line, "Threads:", 8) == 0) {
                threads = strtol(line + 8, NULL, 10);
            }
        }
        if (status != NULL) {
            fclose(status);
        }
        if (threads == 1) {
            break;
        }
    }
    return threads;
}

/* Threads that are neither the caller, nor parked in __workq_kernreturn, nor
 * running a dispatch queue item: what Threads: counted before #1093. */
static int unrecognised_threads(void)
{
    uintptr_t parked = (uintptr_t) dlsym(RTLD_DEFAULT, "__workq_kernreturn");
    thread_act_array_t threads;
    mach_msg_type_number_t count = 0;
    if (parked == 0 || task_threads(mach_task_self(), &threads, &count) != KERN_SUCCESS) {
        return -1;
    }
    thread_act_t self = mach_thread_self();
    int unrecognised = 0;
    for (mach_msg_type_number_t i = 0; i < count; i++) {
        if (threads[i] != self && thread_suspend(threads[i]) == KERN_SUCCESS) {
            uintptr_t pc = 0;
            bool draining = false;
#if defined(__x86_64__)
            x86_thread_state64_t state;
            mach_msg_type_number_t state_count = x86_THREAD_STATE64_COUNT;
            if (thread_get_state(threads[i], x86_THREAD_STATE64, (thread_state_t) &state, &state_count) == KERN_SUCCESS) {
                pc = (uintptr_t) state.__rip;
            }
#elif defined(__arm64__)
            arm_thread_state64_t state;
            mach_msg_type_number_t state_count = ARM_THREAD_STATE64_COUNT;
            if (thread_get_state(threads[i], ARM_THREAD_STATE64, (thread_state_t) &state, &state_count) == KERN_SUCCESS) {
                pc = (uintptr_t) arm_thread_state64_get_pc(state);
            }
#endif
            thread_identifier_info_data_t info;
            mach_msg_type_number_t info_count = THREAD_IDENTIFIER_INFO_COUNT;
            if (thread_info(threads[i], THREAD_IDENTIFIER_INFO, (thread_info_t) &info, &info_count) == KERN_SUCCESS
                && info.dispatch_qaddr != 0) {
                draining = *(void *volatile *) (uintptr_t) info.dispatch_qaddr != NULL;
            }
            thread_resume(threads[i]);
            unrecognised += !(pc >= parked && pc < parked + 32) && !draining;
        }
        mach_port_deallocate(mach_task_self(), threads[i]);
    }
    mach_port_deallocate(mach_task_self(), self);
    vm_deallocate(mach_task_self(), (vm_address_t) threads, count * sizeof(thread_act_t));
    return unrecognised;
}

static atomic_int dispatch_done;

static void spin(void *context)
{
    struct timeval start, now;
    gettimeofday(&start, NULL);
    long micros = (long) (intptr_t) context;
    do {
        gettimeofday(&now, NULL);
    } while ((now.tv_sec - start.tv_sec) * 1000000L + (now.tv_usec - start.tv_usec) < micros);
    atomic_fetch_add(&dispatch_done, 1);
}

/* libdispatch workers never count, in any state (#1093): items of every QoS
 * keep workers starting, running, returning and parking, and items of the
 * highest QoS on every core keep the low-QoS ones waiting for a CPU, as on a
 * loaded CI runner. */
static void test_dispatch_threads(void)
{
    puts("dispatch threads");
    const dispatch_qos_class_t classes[] = {QOS_CLASS_BACKGROUND, QOS_CLASS_UTILITY, QOS_CLASS_DEFAULT,
                                            QOS_CLASS_USER_INITIATED};
    long cpus = sysconf(_SC_NPROCESSORS_ONLN);
    dispatch_group_t group = dispatch_group_create();
    int items = 0, samples = 0, counted = 0, missed = 0, max_extra = 0;
    for (int round = 0; round < 300; round++) {
        for (long i = 0; i < cpus; i++, items++) {
            dispatch_group_async_f(group, dispatch_get_global_queue(QOS_CLASS_USER_INTERACTIVE, 0), (void *) (intptr_t) 3000, spin);
        }
        for (size_t c = 0; c < sizeof classes / sizeof classes[0]; c++, items++) {
            dispatch_group_async_f(group, dispatch_get_global_queue(classes[c], 0), (void *) (intptr_t) (round % 5 * 100),
                                   spin);
        }
        for (int s = 0; s < 3; s++) {
            int before = unrecognised_threads();
            long threads = zygote_threads();
            samples++;
            counted += threads != 1;
            missed += before > 0;
            max_extra = before > max_extra ? before : max_extra;
            if (threads != 1) {
                fprintf(stderr, "  round %d: Threads: %ld\n", round, threads);
            }
            usleep(round % 3 * 500);
        }
    }
    CHECK(dispatch_group_wait(group, dispatch_time(DISPATCH_TIME_NOW, 60 * NSEC_PER_SEC)) == 0);
    CHECK(atomic_load(&dispatch_done) == items);
    CHECK(counted == 0);
    CHECK(zygote_threads() == 1);
    printf("  %d dispatch items, %d samples: Threads: 1 in each; workers neither parked nor draining "
           "in %d samples (up to %d at once)\n",
           items, samples, missed, max_extra);
}

static pthread_mutex_t real_lock = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t real_cond = PTHREAD_COND_INITIALIZER;
static bool real_release;
static atomic_bool real_spinning;

static void *real_parked_thread(void *unused)
{
    (void) unused;
    pthread_mutex_lock(&real_lock);
    while (!real_release) {
        pthread_cond_wait(&real_cond, &real_lock);
    }
    pthread_mutex_unlock(&real_lock);
    return NULL;
}

static void *real_running_thread(void *unused)
{
    (void) unused;
    while (atomic_load(&real_spinning)) {
    }
    return NULL;
}

/* Threads that are not libdispatch workers still count, with workers
 * starting, running and parking around them (#1093): one parked in
 * pthread_cond_wait (neither in __workq_kernreturn nor draining a queue) and
 * one running. Counting them as workers would let the zygote fork(2) with a
 * live thread. Each zygote_threads() call reads up to 41 times over 200 ms
 * and stops at the first Threads: 1, so one read that hides both threads
 * fails the test. */
static void test_real_threads_count(void)
{
    puts("real threads count");
    pthread_t parked, running;
    atomic_store(&real_spinning, true);
    CHECK(pthread_create(&parked, NULL, real_parked_thread, NULL) == 0);
    CHECK(pthread_create(&running, NULL, real_running_thread, NULL) == 0);
    long cpus = sysconf(_SC_NPROCESSORS_ONLN);
    dispatch_group_t group = dispatch_group_create();
    int samples = 0, hidden = 0;
    long fewest = -1;
    for (int round = 0; round < 10; round++) {
        for (long i = 0; i < 2 * cpus; i++) {
            dispatch_group_async_f(group, dispatch_get_global_queue(QOS_CLASS_DEFAULT, 0), (void *) (intptr_t) 20000, spin);
        }
        dispatch_group_async_f(group, dispatch_get_global_queue(QOS_CLASS_BACKGROUND, 0), (void *) (intptr_t) 500, spin);
        long threads = zygote_threads();
        samples++;
        hidden += threads < 3;
        fewest = fewest < 0 || threads < fewest ? threads : fewest;
        if (threads < 3) {
            fprintf(stderr, "  round %d: Threads: %ld with 2 real threads alive\n", round, threads);
        }
    }
    CHECK(dispatch_group_wait(group, dispatch_time(DISPATCH_TIME_NOW, 60 * NSEC_PER_SEC)) == 0);
    CHECK(hidden == 0);
    long settled = zygote_threads();
    CHECK(settled == 3);
    atomic_store(&real_spinning, false);
    CHECK(pthread_join(running, NULL) == 0);
    pthread_mutex_lock(&real_lock);
    real_release = true;
    pthread_cond_broadcast(&real_cond);
    pthread_mutex_unlock(&real_lock);
    CHECK(pthread_join(parked, NULL) == 0);
    CHECK(zygote_threads() == 1);
    printf("  %d samples under load with 2 real threads: Threads: %ld or more; %ld once the workers idle\n", samples,
           fewest, settled);
}

int main(void)
{
    setvbuf(stdout, NULL, _IONBF, 0);
    test_eventfd();
    test_epoll();
    test_signalfd();
    test_seqpacket();
    test_abstract_and_peercred();
    test_private_directory_taken();
    test_private_directory_candidate();
    test_memfd();
    test_proc();
    test_pdeathsig();
    test_dispatch_threads();
    test_real_threads_count();
    if (failures != 0) {
        fprintf(stderr, "darwin compat: %d failure(s)\n", failures);
        return 1;
    }
    printf("darwin compat: ok\n");
    return 0;
}
