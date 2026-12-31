/*
  +----------------------------------------------------------------------+
  | Copyright (c) 2025-2026, Ilia Alshanetsky                            |
  | Copyright (c) 2025-2026, Advanced Internet Designs Inc.              |
  +----------------------------------------------------------------------+
  | This source file is subject to the BSD 3-Clause license that is      |
  | bundled with this package in the file LICENSE.                       |
  +----------------------------------------------------------------------+
  | Author: Ilia Alshanetsky <ilia@ilia.ws>                              |
  +----------------------------------------------------------------------+
*/

#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

#include "php.h"

#include <string.h>
#include <stdint.h>

#include "entity.h"
#include "mdparser_md4c_util.h"
#include "mdparser_utf8.h"
#include "mdparser_md4c_vendor.h"

static unsigned mdu_hex_val(char ch)
{
    if ('0' <= ch && ch <= '9') return ch - '0';
    if ('A' <= ch && ch <= 'F') return ch - 'A' + 10;
    if ('a' <= ch && ch <= 'f') return ch - 'a' + 10;
    return 0;
}

/* Append a codepoint as UTF-8, substituting U+FFFD for NUL / surrogates /
 * out-of-range values. */
void mdparser_md4c_append_cp(smart_str *out, unsigned cp)
{
    char u[4];
    size_t size = mdparser_md4c_encode_cp(u, cp);
    smart_str_appendl(out, u, size);
}

void mdparser_md4c_append_nul_replaced(smart_str *out, const char *text, size_t size)
{
    while (!mdparser_md4c_oom_pending()) {
        const char *nul = memchr(text, '\0', size);
        if (EXPECTED(!nul)) {
            smart_str_appendl(out, text, size);
            return;
        }
        /* Reserve the prefix and replacement together so only one Zend
         * allocation can queue a memory-limit error in this iteration. */
        size_t prefix = (size_t)(nul - text);
        char *dst = smart_str_extend(out, prefix + 3);
        memcpy(dst, text, prefix);
        memcpy(dst + prefix, "\xef\xbf\xbd", 3);
        size -= prefix + 1;
        text = nul + 1;
    }
}

int mdparser_md4c_decode_entity_cps(const char *text, MD_SIZE size, unsigned cps[2])
{
    if (size > 3 && text[1] == '#') {
        unsigned cp = 0;
        if (text[2] == 'x' || text[2] == 'X') {
            for (MD_SIZE k = 3; k < size - 1; k++) cp = 16 * cp + mdu_hex_val(text[k]);
        } else {
            for (MD_SIZE k = 2; k < size - 1; k++) cp = 10 * cp + (unsigned)(text[k] - '0');
        }
        cps[0] = cp;
        return 1;
    }
    /* Common XML escapes and nonbreaking space avoid the general name
     * lookup. Match the complete spelling; all other names still use
     * the vendored table. */
    unsigned common = 0;
    switch (size) {
        case 4:
            if (memcmp(text, "&lt;", 4) == 0) common = '<';
            else if (memcmp(text, "&gt;", 4) == 0) common = '>';
            break;
        case 5:
            if (memcmp(text, "&amp;", 5) == 0) common = '&';
            break;
        case 6:
            if (memcmp(text, "&quot;", 6) == 0) common = '"';
            else if (memcmp(text, "&apos;", 6) == 0) common = '\'';
            else if (memcmp(text, "&nbsp;", 6) == 0) common = 160;
            break;
    }
    if (common) {
        cps[0] = common;
        return 1;
    }
    const ENTITY *e = entity_lookup(text, size);
    if (e == NULL) {
        return 0;
    }
    cps[0] = e->codepoints[0];
    if (e->codepoints[1]) {
        cps[1] = e->codepoints[1];
        return 2;
    }
    return 1;
}

void mdparser_md4c_decode_entity(smart_str *out, const char *text, MD_SIZE size)
{
    unsigned cps[2];
    int n = mdparser_md4c_decode_entity_cps(text, size, cps);
    if (n == 0) {
        smart_str_appendl(out, text, size);
        return;
    }
    for (int k = 0; k < n; k++) {
        mdparser_md4c_append_cp(out, cps[k]);
    }
}

static void mdu_decode_attr(smart_str *out, const MD_ATTRIBUTE *attr)
{
    if (attr == NULL || attr->text == NULL) return;
    for (int i = 0; attr->substr_offsets[i] < attr->size
        && !mdparser_md4c_oom_pending(); i++) {
        MD_TEXTTYPE type = attr->substr_types[i];
        MD_OFFSET off = attr->substr_offsets[i];
        MD_SIZE sz = attr->substr_offsets[i + 1] - off;
        const char *text = attr->text + off;
        if (type == MD_TEXT_NULLCHAR) {
            smart_str_appendl(out, "\xef\xbf\xbd", 3);
        } else if (type == MD_TEXT_ENTITY) {
            mdparser_md4c_decode_entity(out, text, sz);
        } else {
            smart_str_appendl(out, text, sz);
        }
    }
}

void mdparser_md4c_attr_view_init_slow(mdparser_md4c_attr_view *view,
    const MD_ATTRIBUTE *attr)
{
    mdu_decode_attr(&view->storage, attr);
    view->text = view->storage.s ? ZSTR_VAL(view->storage.s) : "";
    view->size = view->storage.s ? ZSTR_LEN(view->storage.s) : 0;
}

/* RFC 3629 lead-byte classification shared by the sequence validator and
 * the maximal-subpart scanner: expected length plus the allowed range for
 * the second byte (overlong / surrogate / >U+10FFFF guards). Returns false
 * when c cannot start a multi-byte sequence. */
typedef struct {
    size_t expect;
    unsigned char min2, max2;
} mdu_seq_info;

static bool mdu_lead_info(unsigned char c, mdu_seq_info *si)
{
    si->min2 = 0x80;
    si->max2 = 0xBF;
    if (c >= 0xC2 && c <= 0xDF)      { si->expect = 2; return true; }
    if (c == 0xE0)                   { si->expect = 3; si->min2 = 0xA0; return true; }
    if (c >= 0xE1 && c <= 0xEC)      { si->expect = 3; return true; }
    if (c == 0xED)                   { si->expect = 3; si->max2 = 0x9F; return true; }
    if (c >= 0xEE && c <= 0xEF)      { si->expect = 3; return true; }
    if (c == 0xF0)                   { si->expect = 4; si->min2 = 0x90; return true; }
    if (c >= 0xF1 && c <= 0xF3)      { si->expect = 4; return true; }
    if (c == 0xF4)                   { si->expect = 4; si->max2 = 0x8F; return true; }
    return false;
}

size_t mdparser_md4c_utf8_seqlen(const unsigned char *p, size_t avail)
{
    unsigned char c = p[0];
    if (c < 0x80) return 1;
    mdu_seq_info si;
    if (!mdu_lead_info(c, &si)) return 0;
    if (avail < si.expect) return 0;
    if (p[1] < si.min2 || p[1] > si.max2) return 0;
    for (size_t k = 2; k < si.expect; k++) {
        if (p[k] < 0x80 || p[k] > 0xBF) return 0;
    }
    return si.expect;
}

/* Length of the Unicode "maximal subpart" of the invalid sequence starting
 * at p: the longest prefix that is still a prefix of some valid sequence.
 * One U+FFFD replaces the whole subpart (W3C/WHATWG replacement policy),
 * so a truncated E2 82 yields one U+FFFD while an out-of-range second byte
 * (e.g. E0 9F) splits into one U+FFFD per offending byte. Callers invoke
 * this only after mdparser_md4c_utf8_seqlen returned 0. */
static size_t mdu_invalid_subpart_len(const unsigned char *p, size_t avail)
{
    unsigned char c = p[0];
    mdu_seq_info si;
    if (c < 0x80 || !mdu_lead_info(c, &si)) return 1;
    if (avail < 2 || p[1] < si.min2 || p[1] > si.max2) return 1;
    size_t n = 2;
    while (n < si.expect && n < avail && p[n] >= 0x80 && p[n] <= 0xBF) n++;
    return n;
}

/* Skip a run of ASCII (<0x80) bytes starting at p[i], using a 64-bit
 * SWAR scan for the common case. Returns the new index. */
static size_t mdu_skip_ascii(const unsigned char *p, size_t i, size_t len)
{
    while (i + 8 <= len) {
        uint64_t w;
        memcpy(&w, p + i, 8);
        if (w & 0x8080808080808080ULL) break;
        i += 8;
    }
    while (i < len && p[i] < 0x80) i++;
    return i;
}

const char *mdparser_md4c_validate_utf8(const char *src, size_t len,
    size_t *out_len, bool *owned)
{
    const unsigned char *p = (const unsigned char *)src;
    /* The SIMD pass covers whole 64-byte chunks; the scalar loop finishes
     * the tail and pins the exact offset of the first bad byte. */
    size_t i = mdparser_utf8_valid_prefix(p, len);
    while (i < len) {
        i = mdu_skip_ascii(p, i, len);
        if (i >= len) break;
        size_t n = mdparser_md4c_utf8_seqlen(p + i, len - i);
        if (n == 0) break;
        i += n;
    }
    if (i >= len) {
        *owned = false;
        *out_len = len;
        return src;
    }
    /* Everything before the first bad byte is copied through unchanged. */
    const size_t valid_prefix = i;
    /* Size the rebuild buffer exactly: valid bytes pass through, each invalid
     * byte expands to a 3-byte U+FFFD. This counting pass mirrors the rebuild
     * loop below, so it avoids the len*3 worst case (768 MB at the 256 MB
     * input cap) when only a handful of bytes are invalid. */
    size_t out_size = valid_prefix;
    size_t clean_streak = 0;
    while (i < len) {
        if (clean_streak >= 16 && len - i >= 64) {
            size_t run = mdparser_utf8_valid_prefix(p + i, len - i);
            clean_streak = 0;
            if (run > 0) {
                out_size += run;
                i += run;
            }
        }
        size_t beg = i;
        i = mdu_skip_ascii(p, i, len);
        out_size += i - beg;
        clean_streak += i - beg;
        if (i >= len) break;
        size_t n = mdparser_md4c_utf8_seqlen(p + i, len - i);
        if (n == 0) {
            i += mdu_invalid_subpart_len(p + i, len - i);
            out_size += 3;
            clean_streak = 0;
        } else {
            out_size += n;
            i += n;
            clean_streak += n;
        }
    }
#ifdef ZEND_HAS_OOM
    /* Invalid bytes can triple the copy. An infallible allocation that large
     * can cross the engine's hard memory limit, which terminates the process;
     * the fallible one queues the memory-limit error and returns NULL. */
    char *dst = femalloc(out_size + 1, true);
    if (!dst) {
        *owned = false;
        *out_len = 0;
        return NULL;
    }
#else
    char *dst = emalloc(out_size + 1);
#endif
    memcpy(dst, p, valid_prefix);
    size_t o = valid_prefix;
    i = valid_prefix;
    clean_streak = 0;
    while (i < len) {
        if (clean_streak >= 16 && len - i >= 64) {
            size_t run = mdparser_utf8_valid_prefix(p + i, len - i);
            clean_streak = 0;
            if (run > 0) {
                memcpy(dst + o, p + i, run);
                o += run;
                i += run;
            }
        }
        /* Bulk-copy ASCII runs (same fast path as the clean scan). */
        size_t beg = i;
        i = mdu_skip_ascii(p, i, len);
        if (i > beg) {
            memcpy(dst + o, p + beg, i - beg);
            o += i - beg;
            clean_streak += i - beg;
        }
        if (i >= len) break;
        size_t n = mdparser_md4c_utf8_seqlen(p + i, len - i);
        if (n == 0) {
            dst[o++] = (char)0xEF; dst[o++] = (char)0xBF; dst[o++] = (char)0xBD;
            i += mdu_invalid_subpart_len(p + i, len - i);
            clean_streak = 0;
        } else {
            memcpy(dst + o, p + i, n);
            o += n;
            i += n;
            clean_streak += n;
        }
    }
    dst[o] = '\0';
    *owned = true;
    *out_len = o;
    return dst;
}
