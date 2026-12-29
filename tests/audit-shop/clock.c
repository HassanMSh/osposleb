/* Test clock. Loaded into the shop's web server only. It adds the number of seconds stored in /clock/offset
   to every reading of the calendar time. Timers (monotonic clocks) stay real. */
#define _GNU_SOURCE
#include <fcntl.h>
#include <sys/mman.h>
#include <sys/syscall.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>
static volatile long long *cell;
static long long off(void) {
    if (!cell) {
        int fd = open("/clock/offset", O_RDONLY);
        if (fd < 0) return 0;
        void *p = mmap(0, 8, PROT_READ, MAP_SHARED, fd, 0);
        close(fd);
        if (p == MAP_FAILED) return 0;
        cell = p;
    }
    return *cell;
}
int clock_gettime(clockid_t id, struct timespec *t) {
    int r = syscall(SYS_clock_gettime, id, t);
    if (!r && (id == CLOCK_REALTIME || id == CLOCK_REALTIME_COARSE)) t->tv_sec += off();
    return r;
}
int gettimeofday(struct timeval *restrict v, void *restrict z) {
    struct timespec t; clock_gettime(CLOCK_REALTIME, &t); (void)z;
    if (v) { v->tv_sec = t.tv_sec; v->tv_usec = t.tv_nsec / 1000; }
    return 0;
}
time_t time(time_t *p) { struct timespec t; clock_gettime(CLOCK_REALTIME, &t); if (p) *p = t.tv_sec; return t.tv_sec; }
int timespec_get(struct timespec *t, int base) { if (base != TIME_UTC) return 0; clock_gettime(CLOCK_REALTIME, t); return base; }
