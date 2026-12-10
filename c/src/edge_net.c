/*
 * Client address behind trusted proxies (port of src/client_ip.rs) and the
 * per-client token buckets of rateLimitPerSecond (src/server.rs RateLimiter),
 * keyed by IPv4 address or IPv6 network (rateLimitIpv6Prefix).
 *
 * A proxy appends the address it received the connection from to
 * X-Forwarded-For, so only the right end of the header is trustworthy: the
 * client is the first address, walking from the right, that was not added by
 * a trusted proxy.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "edge.h"

#define MAX_FORWARDED_HOPS 32

typedef struct ip_address {
    bool v6;
    unsigned char bytes[16];
} ip_address;

static bool canonicalize(ip_address *address)
{
    static const unsigned char mapped[12] = {0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0xff, 0xff};
    if (address->v6 && memcmp(address->bytes, mapped, 12) == 0) {
        memmove(address->bytes, address->bytes + 12, 4);
        address->v6 = false;
    }
    return true;
}

static bool parse_ip(const char *text, size_t length, ip_address *out)
{
    char copy[64];
    if (length == 0 || length >= sizeof copy) {
        return false;
    }
    memcpy(copy, text, length);
    copy[length] = '\0';
    memset(out, 0, sizeof *out);
    if (inet_pton(AF_INET, copy, out->bytes) == 1) {
        out->v6 = false;
        return true;
    }
    if (inet_pton(AF_INET6, copy, out->bytes) == 1) {
        out->v6 = true;
        return canonicalize(out);
    }
    return false;
}

static void format_ip(const ip_address *address, char *out, size_t size)
{
    if (inet_ntop(address->v6 ? AF_INET6 : AF_INET, address->bytes, out, (socklen_t) size) == NULL) {
        snprintf(out, size, "0.0.0.0");
    }
}

bool edge_proxies_add(edge_proxies *proxies, const char *entry, size_t length, char *error, size_t error_size)
{
    edge_trim(&entry, &length);
    if (length == 0) {
        return true;
    }
    edge_proxy_rule rule = {0};
    if (length == 1 && entry[0] == '*') {
        rule.any = true;
    } else {
        const char *slash = memchr(entry, '/', length);
        size_t address_length = slash != NULL ? (size_t) (slash - entry) : length;
        ip_address address;
        bool ok = parse_ip(entry, address_length, &address);
        unsigned width = address.v6 ? 128 : 32;
        unsigned prefix = width;
        if (ok && slash != NULL) {
            const char *digits = slash + 1;
            size_t digit_count = length - address_length - 1;
            unsigned parsed = 0;
            ok = digit_count > 0 && digit_count <= 3;
            for (size_t i = 0; ok && i < digit_count; i++) {
                ok = digits[i] >= '0' && digits[i] <= '9';
                parsed = parsed * 10 + (unsigned) (digits[i] - '0');
            }
            ok = ok && parsed <= 255 && parsed <= width;
            prefix = parsed;
        }
        if (!ok) {
            snprintf(error, error_size, "trusted proxy \"%.*s\" is not an IP address or CIDR range", (int) length, entry);
            return false;
        }
        rule.v6 = address.v6;
        memcpy(rule.address, address.bytes, 16);
        rule.prefix = (uint8_t) prefix;
    }
    edge_proxy_rule *grown = realloc(proxies->rules, (proxies->count + 1) * sizeof *grown);
    if (grown == NULL) {
        snprintf(error, error_size, "out of memory");
        return false;
    }
    proxies->rules = grown;
    proxies->rules[proxies->count++] = rule;
    proxies->any = proxies->any || rule.any;
    return true;
}

void edge_proxies_free(edge_proxies *proxies)
{
    free(proxies->rules);
    proxies->rules = NULL;
    proxies->count = 0;
    proxies->any = false;
}

static bool in_network(const ip_address *address, const edge_proxy_rule *rule)
{
    if (address->v6 != rule->v6) {
        return false;
    }
    unsigned bits = rule->prefix;
    for (unsigned i = 0; bits > 0; i++) {
        unsigned take = bits >= 8 ? 8 : bits;
        unsigned char mask = (unsigned char) (0xff << (8 - take));
        if ((address->bytes[i] & mask) != (rule->address[i] & mask)) {
            return false;
        }
        bits -= take;
    }
    return true;
}

static bool trusts(const edge_proxies *proxies, const ip_address *address)
{
    for (size_t i = 0; i < proxies->count; i++) {
        if (proxies->rules[i].any || in_network(address, &proxies->rules[i])) {
            return true;
        }
    }
    return false;
}

/* An X-Forwarded-For entry: an address, optionally [v6]:port or v4:port. */
static bool parse_forwarded_entry(const char *entry, size_t length, ip_address *out)
{
    edge_trim(&entry, &length);
    if (length == 0 || length > 64) {
        return false;
    }
    if (parse_ip(entry, length, out)) {
        return true;
    }
    if (entry[0] == '[') {
        const char *close = memchr(entry, ']', length);
        return close != NULL && parse_ip(entry + 1, (size_t) (close - entry - 1), out);
    }
    const char *colon = NULL;
    for (size_t i = length; i > 0; i--) {
        if (entry[i - 1] == ':') {
            colon = entry + i - 1;
            break;
        }
    }
    if (colon == NULL) {
        return false;
    }
    size_t port_length = length - (size_t) (colon - entry) - 1;
    if (port_length == 0 || port_length > 5) {
        return false;
    }
    unsigned port = 0;
    for (size_t i = 0; i < port_length; i++) {
        if (colon[1 + i] < '0' || colon[1 + i] > '9') {
            return false;
        }
        port = port * 10 + (unsigned) (colon[1 + i] - '0');
    }
    if (port > 65535) {
        return false;
    }
    char copy[64];
    size_t address_length = (size_t) (colon - entry);
    memcpy(copy, entry, address_length);
    copy[address_length] = '\0';
    memset(out, 0, sizeof *out);
    return inet_pton(AF_INET, copy, out->bytes) == 1;
}

void edge_client_address(const edge_proxies *proxies, const char *peer, const edge_headers *headers, char *out,
                         size_t out_size)
{
    ip_address client;
    if (!parse_ip(peer, strlen(peer), &client)) {
        snprintf(out, out_size, "%s", peer);
        return;
    }
    if (proxies->count == 0 || !trusts(proxies, &client)) {
        format_ip(&client, out, out_size);
        return;
    }
    size_t examined = 0;
    /* later header lines were appended by later proxies: walk from the right */
    for (size_t line = headers->count; line > 0; line--) {
        const pamc_header_view *h = &headers->items[line - 1];
        if (!edge_name_is(h->name, h->name_length, "x-forwarded-for")) {
            continue;
        }
        if (!edge_value_visible(h->value, h->value_length)) {
            format_ip(&client, out, out_size);
            return;
        }
        size_t end = h->value_length;
        for (;;) {
            size_t start = end;
            while (start > 0 && h->value[start - 1] != ',') {
                start--;
            }
            if (++examined > MAX_FORWARDED_HOPS) {
                format_ip(&client, out, out_size);
                return;
            }
            ip_address address;
            if (!parse_forwarded_entry(h->value + start, end - start, &address)) {
                format_ip(&client, out, out_size);
                return;
            }
            client = address;
            if (!trusts(proxies, &client)) {
                format_ip(&client, out, out_size);
                return;
            }
            if (start == 0) {
                break;
            }
            end = start - 1;
        }
    }
    format_ip(&client, out, out_size);
}

/* ---- rate limit ---- */

#define RATE_LIMIT_MAX_CLIENTS 65536
#define RATE_LIMIT_IDLE_US 2000000u
#define RATE_LIMIT_SWEEP_US 1000000u
#define RATE_BUCKETS 16384

/* One token bucket per client key, in a hash chain and in a list ordered from
 * the least to the most recently used, so a full table evicts in O(1) and the
 * sweep stops at the first bucket that is still active. */
typedef struct rate_bucket {
    struct rate_bucket *next;
    struct rate_bucket *older;
    struct rate_bucket *newer;
    double available;
    uint64_t updated;
    char client[48];
} rate_bucket;

static rate_bucket **rate_table;
static rate_bucket *rate_oldest;
static rate_bucket *rate_newest;
static size_t rate_count;
static uint64_t last_sweep;
static bool swept;

void edge_rate_limit_key(const char *client, unsigned ipv6_prefix, char *out, size_t size)
{
    /* NAT64 (RFC 6052 well-known prefix): the IPv4 client behind the gateway. */
    static const unsigned char nat64[12] = {0, 0x64, 0xff, 0x9b, 0, 0, 0, 0, 0, 0, 0, 0};
    size_t length = strlen(client);
    /* The runtime hands over canonical text (edge_client_address, the peer's
     * inet_ntop), so without a colon it is an IPv4 address (or not an
     * address at all) and is its own key: no parsing on the common path. */
    if (memchr(client, ':', length) == NULL) {
        size_t copied = length < size ? length : size - 1;
        memcpy(out, client, copied);
        out[copied] = '\0';
        return;
    }
    ip_address address;
    if (!parse_ip(client, length, &address)) {
        snprintf(out, size, "%s", client);
        return;
    }
    if (address.v6 && memcmp(address.bytes, nat64, sizeof nat64) == 0) {
        memmove(address.bytes, address.bytes + 12, 4);
        memset(address.bytes + 4, 0, 12);
        address.v6 = false;
    }
    if (!address.v6 || ipv6_prefix >= 128) {
        format_ip(&address, out, size);
        return;
    }
    if (ipv6_prefix < RATE_LIMIT_MIN_IPV6_PREFIX) {
        ipv6_prefix = RATE_LIMIT_MIN_IPV6_PREFIX;
    }
    unsigned full = ipv6_prefix / 8;
    unsigned bits = ipv6_prefix % 8;
    if (bits != 0) {
        address.bytes[full] &= (unsigned char) (0xffu << (8 - bits));
        full++;
    }
    memset(address.bytes + full, 0, 16 - full);
    /* "<network>/<prefix>", the prefix (32..127) written by hand: this runs
     * for every request of an IPv6 client. */
    format_ip(&address, out, size);
    size_t used = strlen(out);
    if (used + 5 <= size) {
        char *end = out + used;
        *end++ = '/';
        if (ipv6_prefix >= 100) {
            *end++ = (char) ('0' + ipv6_prefix / 100);
        }
        *end++ = (char) ('0' + ipv6_prefix / 10 % 10);
        *end++ = (char) ('0' + ipv6_prefix % 10);
        *end = '\0';
    }
}

static void lru_unlink(rate_bucket *bucket)
{
    if (bucket->older != NULL) {
        bucket->older->newer = bucket->newer;
    } else {
        rate_oldest = bucket->newer;
    }
    if (bucket->newer != NULL) {
        bucket->newer->older = bucket->older;
    } else {
        rate_newest = bucket->older;
    }
    bucket->older = bucket->newer = NULL;
}

static void lru_append(rate_bucket *bucket)
{
    bucket->older = rate_newest;
    bucket->newer = NULL;
    if (rate_newest != NULL) {
        rate_newest->newer = bucket;
    } else {
        rate_oldest = bucket;
    }
    rate_newest = bucket;
}

static size_t rate_index(const char *client)
{
    return edge_hash(client, strlen(client)) & (RATE_BUCKETS - 1);
}

static void rate_remove(rate_bucket *bucket)
{
    rate_bucket **slot = &rate_table[rate_index(bucket->client)];
    while (*slot != bucket) {
        slot = &(*slot)->next;
    }
    *slot = bucket->next;
    lru_unlink(bucket);
    free(bucket);
    rate_count--;
}

/* Buckets idle for RATE_LIMIT_IDLE_US are full again: drop them, oldest first. */
static void sweep(uint64_t now)
{
    while (rate_oldest != NULL && now - rate_oldest->updated >= RATE_LIMIT_IDLE_US) {
        rate_remove(rate_oldest);
    }
    last_sweep = now;
    swept = true;
}

bool edge_rate_limited(const char *client, uint32_t limit, uint64_t now)
{
    if (limit == 0) {
        return false;
    }
    if (rate_table == NULL) {
        rate_table = calloc(RATE_BUCKETS, sizeof *rate_table);
        if (rate_table == NULL) {
            return false;
        }
    }
    if (!swept || now - last_sweep >= RATE_LIMIT_SWEEP_US) {
        sweep(now);
    }
    double capacity = (double) limit;
    size_t index = rate_index(client);
    rate_bucket *bucket = rate_table[index];
    while (bucket != NULL && strcmp(bucket->client, client) != 0) {
        bucket = bucket->next;
    }
    if (bucket != NULL) {
        if (now - bucket->updated >= RATE_LIMIT_IDLE_US) {
            bucket->available = capacity;
            bucket->updated = now;
        }
        lru_unlink(bucket);
    } else {
        /* A full table forgets the client seen least recently instead of
         * refusing every new one. */
        if (rate_count >= RATE_LIMIT_MAX_CLIENTS) {
            rate_remove(rate_oldest);
        }
        bucket = malloc(sizeof *bucket);
        if (bucket == NULL) {
            return true;
        }
        snprintf(bucket->client, sizeof bucket->client, "%s", client);
        bucket->available = capacity;
        bucket->updated = now;
        bucket->next = rate_table[index];
        rate_table[index] = bucket;
        rate_count++;
    }
    lru_append(bucket);
    double elapsed = (double) (now - bucket->updated) / 1e6;
    bucket->available += elapsed * capacity;
    if (bucket->available > capacity) {
        bucket->available = capacity;
    }
    bucket->updated = now;
    if (bucket->available < 1.0) {
        return true;
    }
    bucket->available -= 1.0;
    return false;
}

size_t edge_rate_limit_clients(void)
{
    return rate_count;
}

void edge_rate_limit_free(void)
{
    if (rate_table == NULL) {
        return;
    }
    for (size_t i = 0; i < RATE_BUCKETS; i++) {
        rate_bucket *bucket = rate_table[i];
        while (bucket != NULL) {
            rate_bucket *next = bucket->next;
            free(bucket);
            bucket = next;
        }
    }
    free(rate_table);
    rate_table = NULL;
    rate_oldest = rate_newest = NULL;
    rate_count = 0;
    swept = false;
}
