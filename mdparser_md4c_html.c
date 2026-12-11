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
#include "zend_smart_str.h"

#include <limits.h>
#include <stdint.h>
#include <string.h>

#ifdef PHP_WIN32
# include <ws2tcpip.h>
#else
# include <arpa/inet.h>
#endif

#if !defined(MDPARSER_DISABLE_SIMD) && (defined(__x86_64__) || defined(_M_X64))
# define MDM_SIMD_SSE2 1
# include <emmintrin.h>
# if defined(_MSC_VER) && !defined(__clang__)
#  include <intrin.h>
static zend_always_inline unsigned mdm_ctz32(uint32_t m)
{
    unsigned long idx;
    _BitScanForward(&idx, m);
    return (unsigned)idx;
}
# else
static zend_always_inline unsigned mdm_ctz32(uint32_t m)
{
    return (unsigned)__builtin_ctz(m);
}
# endif
#elif !defined(MDPARSER_DISABLE_SIMD) && defined(__aarch64__) \
    && (defined(__ARM_NEON) || defined(__ARM_NEON__)) \
    && (defined(__AARCH64EL__) || defined(_M_ARM64) \
        || (defined(__BYTE_ORDER__) && __BYTE_ORDER__ == __ORDER_LITTLE_ENDIAN__))
# define MDM_SIMD_NEON 1
# include <arm_neon.h>
#endif

#include "md4c.h"
#include "mdparser_md4c_html.h"
#include "mdparser_md4c_util.h"
#include "mdparser_md4c_slug.h"
#include "mdparser_md4c_vendor.h"

/* Naming: file-static helpers use render_* for tag/node open/close jobs
 * and out_* for raw-bytes-to-buffer jobs; decode/entity/escape helpers
 * and predicates keep their names. */

/* Status codes returned via the *status out-param. */
#define MDM_OK            0
#define MDM_ERR_PARSE     1   /* md_parse returned non-zero */
#define MDM_ERR_MEMORY    2   /* budget refusal or genuine libc NULL */

const char *mdparser_md4c_status_message(int status)
{
    switch (status) {
        case MDM_ERR_PARSE:
            return "mdparser: md4c parser failed";
        case MDM_ERR_MEMORY:
            return "mdparser: parse out of memory (allocation failed or mdparser.parse_memory_limit exceeded)";
        default:
            return "mdparser: unknown error";
    }
}

/* ===================================================================
 * Render context
 * =================================================================== */

typedef struct {
    smart_str *cur;         /* active output target */
    smart_str main;         /* document buffer */
    int render_opts;        /* MDPARSER_RF_* */
    bool wikilinks_enabled;
    int image_nesting_level;

    /* heading-anchor streaming state */
    bool in_heading;
    int heading_level;
    smart_str heading_html; /* buffered inner HTML of current heading */
    smart_str heading_text; /* plain text of current heading, for the slug */
    smart_str slug_buf;     /* reusable slugify buffer */
    mdm_slugs slugs;

    /* SmartyPants quote context: last normal-text byte emitted (0 at
     * start / after a structural boundary we treat as left-context). */
    unsigned char prev_char;
    /* Render source span, used to spot physical line starts. */
    const char *src_begin;
    const char *src_end;
} mdm_ctx;

#define NEED_HTML_ESC_FLAG 0x1
#define NEED_URL_ESC_FLAG  0x2

#define ISDIGIT(ch) ('0' <= (ch) && (ch) <= '9')
#define ISLOWER(ch) ('a' <= (ch) && (ch) <= 'z')
#define ISUPPER(ch) ('A' <= (ch) && (ch) <= 'Z')
#define ISALNUM(ch) (ISLOWER(ch) || ISUPPER(ch) || ISDIGIT(ch))

static zend_always_inline void out_append(mdm_ctx *r, const char *s, size_t n)
{
    smart_str_appendl(r->cur, s, n);
}
#define OUT_LIT(r, lit) out_append((r), "" lit, sizeof(lit) - 1)

/* Escape-classification map. It depends only on fixed character sets, so it
 * is built once at MINIT instead of rebuilt (256 iterations + strchr scans)
 * on every render. */
static char mdm_escape_map_template[256];

void mdparser_md4c_html_minit(void)
{
    for (int i = 0; i < 256; i++) {
        unsigned char ch = (unsigned char)i;
        mdm_escape_map_template[i] = 0;
        /* NUL is replaced with U+FFFD (same policy as MD_TEXT_NULLCHAR). */
        if (ch == 0 || strchr("\"&<>", ch) != NULL)
            mdm_escape_map_template[i] |= NEED_HTML_ESC_FLAG;
        if (ch == 0 || (!ISALNUM(ch) && strchr("~-_.+!*(),%#@?=;:/$", ch) == NULL))
            mdm_escape_map_template[i] |= NEED_URL_ESC_FLAG;
    }
}

/* Conditional newline: append '\n' only if the buffer is non-empty and
 * doesn't already end in one. Mirrors the CommonMark reference renderer's
 * `cr()`, which reproduces its inter-block whitespace (`<li>\n<pre>`). */
static void out_cr(mdm_ctx *r)
{
    zend_string *s = r->cur->s;
    if (s && ZSTR_LEN(s) > 0 && ZSTR_VAL(s)[ZSTR_LEN(s) - 1] != '\n')
        smart_str_appendc(r->cur, '\n');
}

/* Locale-independent ASCII case-insensitive compare (scheme/tag names). */
static int mdm_ascii_ncasecmp(const char *a, const char *b, size_t n);

/* ===================================================================
 * Escaping helpers (ported from md4c-html.c, output to smart_str)
 * =================================================================== */

static zend_always_inline char *mdm_emit_html_escaped(char *dst, unsigned char ch)
{
    switch (ch) {
        case '\0': memcpy(dst, "\xef\xbf\xbd", 3); return dst + 3;
        case '"':  memcpy(dst, "&quot;", 6); return dst + 6;
        case '&':  memcpy(dst, "&amp;", 5);  return dst + 5;
        case '<':  memcpy(dst, "&lt;", 4);   return dst + 4;
        case '>':  memcpy(dst, "&gt;", 4);   return dst + 4;
        default:   *dst++ = (char)ch;        return dst;
    }
}

static void mdm_escape_html(mdm_ctx *r, const char *data, size_t size)
{
    if (size == 0) {
        return;
    }
    smart_str *out = r->cur;
    const unsigned char *p = (const unsigned char *)data;
    const unsigned char *end = p + size;

#ifdef MDM_SIMD_SSE2
    const __m128i v_nul  = _mm_setzero_si128();
    const __m128i v_quot = _mm_set1_epi8('"');
    const __m128i v_amp  = _mm_set1_epi8('&');
    const __m128i v_lt   = _mm_set1_epi8('<');
    const __m128i v_gt   = _mm_set1_epi8('>');
#elif defined(MDM_SIMD_NEON)
    const uint8x16_t v_nul  = vdupq_n_u8(0);
    const uint8x16_t v_quot = vdupq_n_u8('"');
    const uint8x16_t v_amp  = vdupq_n_u8('&');
    const uint8x16_t v_lt   = vdupq_n_u8('<');
    const uint8x16_t v_gt   = vdupq_n_u8('>');
#endif

    bool grew_once = false;
    while (p < end) {
        if (UNEXPECTED(mdparser_md4c_oom_pending())) {
            return;
        }
        size_t rem = (size_t)(end - p);
        size_t min_avail = rem < 24 ? rem + 6 : 24;
        if (UNEXPECTED(!out->s || out->a - ZSTR_LEN(out->s) < min_avail)) {
            size_t grow = (!grew_once && rem <= (16U << 20))
                ? rem + 6
                : (rem < (2U << 20) ? rem + 6 : (2U << 20) + 6);
            grew_once = true;
            smart_str_alloc(out, grow, 0);
            if (UNEXPECTED(mdparser_md4c_oom_pending())) {
                return;
            }
        }
        size_t len = ZSTR_LEN(out->s);
        char *dst = ZSTR_VAL(out->s) + len;
        size_t avail = out->a - len;

#ifdef MDM_SIMD_SSE2
        while (p + 16 <= end && avail >= 22) {
            __m128i v = _mm_loadu_si128((const __m128i *)p);
            __m128i m = _mm_or_si128(_mm_cmpeq_epi8(v, v_nul),
                _mm_or_si128(_mm_cmpeq_epi8(v, v_quot),
                _mm_or_si128(_mm_cmpeq_epi8(v, v_amp),
                _mm_or_si128(_mm_cmpeq_epi8(v, v_lt), _mm_cmpeq_epi8(v, v_gt)))));
            uint32_t mask = (uint32_t)_mm_movemask_epi8(m);
            if (EXPECTED(mask == 0)) {
                _mm_storeu_si128((__m128i *)dst, v);
                p += 16;
                dst += 16;
                avail -= 16;
            } else if (avail >= 16 * 6) {
                /* Finish the whole scanned chunk when every byte could expand. */
                char *start = dst;
                size_t copied = 0;
                do {
                    size_t k = mdm_ctz32(mask);
                    if (k != copied) {
                        memcpy(dst, p + copied, k - copied);
                        dst += k - copied;
                    }
                    dst = mdm_emit_html_escaped(dst, p[k]);
                    copied = k + 1;
                    mask &= mask - 1;
                } while (mask);
                if (copied < 16) {
                    memcpy(dst, p + copied, 16 - copied);
                    dst += 16 - copied;
                }
                p += 16;
                avail -= (size_t)(dst - start);
            } else {
                size_t k = mdm_ctz32(mask);
                if (k > 0) {
                    memcpy(dst, p, k);
                    p += k;
                    dst += k;
                    avail -= k;
                }
                char *next_dst = mdm_emit_html_escaped(dst, *p++);
                avail -= (size_t)(next_dst - dst);
                dst = next_dst;
            }
        }
#elif defined(MDM_SIMD_NEON)
        while (p + 16 <= end && avail >= 22) {
            uint8x16_t v = vld1q_u8(p);
            uint8x16_t m = vorrq_u8(vceqq_u8(v, v_nul),
                vorrq_u8(vceqq_u8(v, v_quot),
                vorrq_u8(vceqq_u8(v, v_amp),
                vorrq_u8(vceqq_u8(v, v_lt), vceqq_u8(v, v_gt)))));
            uint64x2_t m64 = vreinterpretq_u64_u8(m);
            uint64_t lo = vgetq_lane_u64(m64, 0);
            uint64_t hi = vgetq_lane_u64(m64, 1);
            if (EXPECTED((lo | hi) == 0)) {
                vst1q_u8((uint8_t *)dst, v);
                p += 16;
                dst += 16;
                avail -= 16;
            } else {
                size_t k = lo ? (size_t)(__builtin_ctzll(lo) >> 3)
                              : 8 + (size_t)(__builtin_ctzll(hi) >> 3);
                if (k > 0) {
                    memcpy(dst, p, k);
                    p += k;
                    dst += k;
                    avail -= k;
                }
                char *next_dst = mdm_emit_html_escaped(dst, *p++);
                avail -= (size_t)(next_dst - dst);
                dst = next_dst;
            }
        }
#endif

        while (p < end && avail >= 6) {
            unsigned char ch = *p++;
            if (EXPECTED(!(mdm_escape_map_template[ch] & NEED_HTML_ESC_FLAG))) {
                *dst++ = (char)ch;
                avail--;
            } else {
                char *next_dst = mdm_emit_html_escaped(dst, ch);
                avail -= (size_t)(next_dst - dst);
                dst = next_dst;
            }
        }
        ZSTR_LEN(out->s) = (size_t)(dst - ZSTR_VAL(out->s));
    }
}

static zend_always_inline char *mdm_emit_url_escaped(char *dst, unsigned char ch)
{
    static const char hex_chars[] = "0123456789ABCDEF";
    if (ch == '&') {
        memcpy(dst, "&amp;", 5);
        return dst + 5;
    }
    dst[0] = '%';
    dst[1] = hex_chars[(ch >> 4) & 0xf];
    dst[2] = hex_chars[ch & 0xf];
    return dst + 3;
}

static void mdm_escape_url(mdm_ctx *r, const char *data, size_t size)
{
    if (size == 0) {
        return;
    }
    smart_str *out = r->cur;
    const unsigned char *p = (const unsigned char *)data;
    const unsigned char *end = p + size;

#ifdef MDM_SIMD_SSE2
    const __m128i v_sign   = _mm_set1_epi8((char)0x80);
    const __m128i v_off21  = _mm_set1_epi8(0x21);
    const __m128i v_span5d = _mm_set1_epi8((char)(0x5D ^ 0x80));
    const __m128i v_off5b  = _mm_set1_epi8(0x5B);
    const __m128i v_span6  = _mm_set1_epi8((char)(6 ^ 0x80));
    const __m128i v_us     = _mm_set1_epi8('_');
    const __m128i v_off7b  = _mm_set1_epi8(0x7B);
    const __m128i v_span3  = _mm_set1_epi8((char)(3 ^ 0x80));
    const __m128i v_quot   = _mm_set1_epi8('"');
    const __m128i v_amp    = _mm_set1_epi8('&');
    const __m128i v_apos   = _mm_set1_epi8('\'');
    const __m128i v_lt     = _mm_set1_epi8('<');
    const __m128i v_gt     = _mm_set1_epi8('>');
#elif defined(MDM_SIMD_NEON)
    const uint8x16_t v_off21  = vdupq_n_u8(0x21);
    const uint8x16_t v_span5d = vdupq_n_u8(0x5D);
    const uint8x16_t v_off5b  = vdupq_n_u8(0x5B);
    const uint8x16_t v_span5  = vdupq_n_u8(5);
    const uint8x16_t v_us     = vdupq_n_u8('_');
    const uint8x16_t v_off7b  = vdupq_n_u8(0x7B);
    const uint8x16_t v_span2  = vdupq_n_u8(2);
    const uint8x16_t v_quot   = vdupq_n_u8('"');
    const uint8x16_t v_amp    = vdupq_n_u8('&');
    const uint8x16_t v_apos   = vdupq_n_u8('\'');
    const uint8x16_t v_lt     = vdupq_n_u8('<');
    const uint8x16_t v_gt     = vdupq_n_u8('>');
#endif

    bool grew_once = false;
    while (p < end) {
        if (UNEXPECTED(mdparser_md4c_oom_pending())) {
            return;
        }
        size_t rem = (size_t)(end - p);
        size_t min_avail = rem < 21 ? rem + 5 : 21;
        if (UNEXPECTED(!out->s || out->a - ZSTR_LEN(out->s) < min_avail)) {
            size_t grow = (!grew_once && rem <= (16U << 20))
                ? rem + 5
                : (rem < (2U << 20) ? rem + 5 : (2U << 20) + 5);
            grew_once = true;
            smart_str_alloc(out, grow, 0);
            if (UNEXPECTED(mdparser_md4c_oom_pending())) {
                return;
            }
        }
        size_t len = ZSTR_LEN(out->s);
        char *dst = ZSTR_VAL(out->s) + len;
        size_t avail = out->a - len;

#ifdef MDM_SIMD_SSE2
        while (p + 16 <= end && avail >= 21) {
            __m128i v = _mm_loadu_si128((const __m128i *)p);
            __m128i out_rng = _mm_cmpgt_epi8(
                _mm_xor_si128(_mm_sub_epi8(v, v_off21), v_sign), v_span5d);
            __m128i in_5b60 = _mm_andnot_si128(_mm_cmpeq_epi8(v, v_us),
                _mm_cmplt_epi8(_mm_xor_si128(_mm_sub_epi8(v, v_off5b), v_sign), v_span6));
            __m128i in_7b7d = _mm_cmplt_epi8(
                _mm_xor_si128(_mm_sub_epi8(v, v_off7b), v_sign), v_span3);
            __m128i singles = _mm_or_si128(_mm_cmpeq_epi8(v, v_quot),
                _mm_or_si128(_mm_cmpeq_epi8(v, v_amp),
                _mm_or_si128(_mm_cmpeq_epi8(v, v_apos),
                _mm_or_si128(_mm_cmpeq_epi8(v, v_lt), _mm_cmpeq_epi8(v, v_gt)))));
            __m128i m = _mm_or_si128(_mm_or_si128(out_rng, in_5b60),
                _mm_or_si128(in_7b7d, singles));
            uint32_t mask = (uint32_t)_mm_movemask_epi8(m);
            if (EXPECTED(mask == 0)) {
                _mm_storeu_si128((__m128i *)dst, v);
                p += 16;
                dst += 16;
                avail -= 16;
            } else {
                size_t k = mdm_ctz32(mask);
                if (k > 0) {
                    memcpy(dst, p, k);
                    p += k;
                    dst += k;
                    avail -= k;
                }
                char *next_dst = mdm_emit_url_escaped(dst, *p++);
                avail -= (size_t)(next_dst - dst);
                dst = next_dst;
            }
        }
#elif defined(MDM_SIMD_NEON)
        while (p + 16 <= end && avail >= 21) {
            uint8x16_t v = vld1q_u8(p);
            uint8x16_t out_rng = vcgtq_u8(vsubq_u8(v, v_off21), v_span5d);
            uint8x16_t in_5b60 = vbicq_u8(
                vcleq_u8(vsubq_u8(v, v_off5b), v_span5), vceqq_u8(v, v_us));
            uint8x16_t in_7b7d = vcleq_u8(vsubq_u8(v, v_off7b), v_span2);
            uint8x16_t singles = vorrq_u8(vceqq_u8(v, v_quot),
                vorrq_u8(vceqq_u8(v, v_amp),
                vorrq_u8(vceqq_u8(v, v_apos),
                vorrq_u8(vceqq_u8(v, v_lt), vceqq_u8(v, v_gt)))));
            uint8x16_t m = vorrq_u8(vorrq_u8(out_rng, in_5b60),
                vorrq_u8(in_7b7d, singles));
            uint64x2_t m64 = vreinterpretq_u64_u8(m);
            uint64_t lo = vgetq_lane_u64(m64, 0);
            uint64_t hi = vgetq_lane_u64(m64, 1);
            if (EXPECTED((lo | hi) == 0)) {
                vst1q_u8((uint8_t *)dst, v);
                p += 16;
                dst += 16;
                avail -= 16;
            } else {
                size_t k = lo ? (size_t)(__builtin_ctzll(lo) >> 3)
                              : 8 + (size_t)(__builtin_ctzll(hi) >> 3);
                if (k > 0) {
                    memcpy(dst, p, k);
                    p += k;
                    dst += k;
                    avail -= k;
                }
                char *next_dst = mdm_emit_url_escaped(dst, *p++);
                avail -= (size_t)(next_dst - dst);
                dst = next_dst;
            }
        }
#endif

        while (p < end && avail >= 5) {
            unsigned char ch = *p++;
            if (EXPECTED(!(mdm_escape_map_template[ch] & NEED_URL_ESC_FLAG))) {
                *dst++ = (char)ch;
                avail--;
            } else {
                char *next_dst = mdm_emit_url_escaped(dst, ch);
                avail -= (size_t)(next_dst - dst);
                dst = next_dst;
            }
        }
        ZSTR_LEN(out->s) = (size_t)(dst - ZSTR_VAL(out->s));
    }
}

static void mdm_append_codepoint(mdm_ctx *r, unsigned cp)
{
    static const char repl[] = { (char)0xef, (char)0xbf, (char)0xbd };
    unsigned char u[4];
    size_t n;
    if (cp <= 0x7f)        { n = 1; u[0] = cp; }
    else if (cp <= 0x7ff)  { n = 2; u[0] = 0xc0 | ((cp >> 6) & 0x1f); u[1] = 0x80 | (cp & 0x3f); }
    else if (cp <= 0xffff) { n = 3; u[0] = 0xe0 | ((cp >> 12) & 0xf); u[1] = 0x80 | ((cp >> 6) & 0x3f); u[2] = 0x80 | (cp & 0x3f); }
    else                   { n = 4; u[0] = 0xf0 | ((cp >> 18) & 0x7); u[1] = 0x80 | ((cp >> 12) & 0x3f); u[2] = 0x80 | ((cp >> 6) & 0x3f); u[3] = 0x80 | (cp & 0x3f); }
    if (0 < cp && cp <= 0x10ffff && (cp < 0xd800 || cp > 0xdfff))
        out_append(r, (char *)u, n);
    else
        out_append(r, repl, sizeof(repl));
}

/* Append a codepoint's UTF-8 with HTML-escaping applied: a decoded
 * `&amp;`/`&lt;` must re-escape to `&amp;`/`&lt;`, never emit a raw
 * & < > (which would be an injection vector). */
static void mdm_append_codepoint_escaped(mdm_ctx *r, unsigned cp)
{
    static const char repl[] = { (char)0xef, (char)0xbf, (char)0xbd };
    unsigned char u[4];
    size_t n;
    if (cp <= 0x7f)        { n = 1; u[0] = cp; }
    else if (cp <= 0x7ff)  { n = 2; u[0] = 0xc0 | ((cp >> 6) & 0x1f); u[1] = 0x80 | (cp & 0x3f); }
    else if (cp <= 0xffff) { n = 3; u[0] = 0xe0 | ((cp >> 12) & 0xf); u[1] = 0x80 | ((cp >> 6) & 0x3f); u[2] = 0x80 | (cp & 0x3f); }
    else                   { n = 4; u[0] = 0xf0 | ((cp >> 18) & 0x7); u[1] = 0x80 | ((cp >> 12) & 0x3f); u[2] = 0x80 | ((cp >> 6) & 0x3f); u[3] = 0x80 | (cp & 0x3f); }
    if (0 < cp && cp <= 0x10ffff && (cp < 0xd800 || cp > 0xdfff))
        mdm_escape_html(r, (char *)u, n);
    else
        out_append(r, repl, sizeof(repl));
}

/* Render an entity reference ("&amp;", "&#x41;") as its UTF-8 codepoint(s),
 * HTML-escaped, or escaped verbatim if unknown. Returns the last codepoint
 * for SmartyPants quote context. */
static unsigned render_entity(mdm_ctx *r, const char *text, size_t size)
{
    unsigned cps[2];
    int n = mdparser_md4c_decode_entity_cps(text, (MD_SIZE)size, cps);
    if (n == 0) {
        /* Unknown entity: escape the raw text (never emit a bare '&'). */
        mdm_escape_html(r, text, size);
        return UINT_MAX;
    }
    for (int k = 0; k < n; k++) {
        mdm_append_codepoint_escaped(r, cps[k]);
    }
    return cps[n - 1];
}

/* ===================================================================
 * Safe-mode URL scheme filter
 *
 * md4c does no URL sanitization. In safe mode (default), neutralize
 * dangerous schemes the way the CommonMark reference renderer does: block javascript:, vbscript:,
 * file:, and data: (except data:image/{gif,png,jpeg,webp}, image src only).
 * An unsafe URL renders as an empty attribute value.
 *
 * SECURITY: the caller MUST pass the fully ENTITY-DECODED url bytes. md4c
 * hands attributes out entity-undecoded, so checking the raw bytes lets an
 * entity-encoded colon (`javascript&colon;`) hide the scheme from this scan
 * while the rendered (decoded) attribute is a live `javascript:` link.
 * Always decode -> check -> emit. `image_context` is true only for
 * <img src>; data: is rejected in <a href> (a navigable data: document).
 * =================================================================== */

static bool mdm_url_is_safe(const char *url, size_t len, bool image_context)
{
    size_t i = 0;
    /* Skip leading control/space bytes, mirroring browser tolerance. */
    while (i < len && (unsigned char)url[i] <= 0x20) i++;
    if (i >= len) return true;

    /* Every blocked scheme starts with j/v/f/d (case-insensitive); ordinary
     * http:, https:, mailto:, /relative, and #fragment URLs exit in 1 check. */
    unsigned char first = (unsigned char)url[i] | 0x20;
    if (EXPECTED(first != 'j' && first != 'v' && first != 'f' && first != 'd')) {
        return true;
    }

    /* Find a scheme: letters up to ':'. No ':' before a path/query/frag
     * delimiter means a relative URL, which is safe. */
    size_t s = i;
    while (i < len && url[i] != ':' && url[i] != '/' && url[i] != '?' && url[i] != '#')
        i++;
    if (i >= len || url[i] != ':') return true;  /* no scheme -> relative */

    size_t scheme_len = i - s;
    #define SCHEME_IS(lit) (scheme_len == sizeof(lit) - 1 && \
        mdm_ascii_ncasecmp(url + s, lit, sizeof(lit) - 1) == 0)

    if (SCHEME_IS("javascript") || SCHEME_IS("vbscript") || SCHEME_IS("file"))
        return false;

    if (SCHEME_IS("data")) {
        /* data: is only ever safe as an inline image source, and only for
         * the four raster image types. Reject it in link context outright. */
        if (!image_context) return false;
        const char *rest = url + i + 1;
        size_t rest_len = len - (i + 1);
        static const struct { const char *mime; size_t len; } ok[] = {
            { "image/gif",  sizeof("image/gif") - 1 },
            { "image/png",  sizeof("image/png") - 1 },
            { "image/jpeg", sizeof("image/jpeg") - 1 },
            { "image/webp", sizeof("image/webp") - 1 },
        };
        for (size_t k = 0; k < sizeof(ok) / sizeof(ok[0]); k++) {
            size_t ol = ok[k].len;
            /* Require an exact MIME match terminated by ';' or ',' (or the
             * whole URL): a bare prefix check would pass image/png+xml,
             * image/pnghtml, etc. */
            if (rest_len >= ol && mdm_ascii_ncasecmp(rest, ok[k].mime, ol) == 0 &&
                (rest_len == ol || rest[ol] == ';' || rest[ol] == ','))
                return true;
        }
        return false;
    }
    #undef SCHEME_IS
    return true;
}

static int mdm_ascii_ncasecmp(const char *a, const char *b, size_t n)
{
    for (size_t i = 0; i < n; i++) {
        unsigned char x = (unsigned char)a[i], y = (unsigned char)b[i];
        if (x >= 'A' && x <= 'Z') x += 'a' - 'A';
        if (y >= 'A' && y <= 'Z') y += 'a' - 'A';
        if (x != y) return (int)x - (int)y;
    }
    return 0;
}

/* ===================================================================
 * GFM tagfilter (unsafe mode only)
 *
 * In safe mode all raw HTML is escaped, so the blocklist is moot. In
 * unsafe mode, escape the leading '<' of any open/close tag whose name
 * is one of the GFM-dangerous set, leaving everything else verbatim.
 * =================================================================== */

static bool mdm_tagfilter_blocked(const char *p, size_t avail)
{
    static const struct { const char *name; size_t len; } tags[] = {
        { "title",     sizeof("title") - 1 },
        { "textarea",  sizeof("textarea") - 1 },
        { "style",     sizeof("style") - 1 },
        { "xmp",       sizeof("xmp") - 1 },
        { "iframe",    sizeof("iframe") - 1 },
        { "noembed",   sizeof("noembed") - 1 },
        { "noframes",  sizeof("noframes") - 1 },
        { "script",    sizeof("script") - 1 },
        { "plaintext", sizeof("plaintext") - 1 },
    };
    if (avail < 3) return false;
    /* p points just past '<' (and past '/' for a close tag). */
    for (size_t k = 0; k < sizeof(tags) / sizeof(tags[0]); k++) {
        size_t tl = tags[k].len;
        if (avail < tl) continue;
        if (mdm_ascii_ncasecmp(p, tags[k].name, tl) != 0) continue;
        /* Must be followed by a tag-name terminator. */
        char d = (avail > tl) ? p[tl] : '>';
        if (d == ' ' || d == '\t' || d == '\n' || d == '\r' || d == '\f'
            || d == '>' || d == '/')
            return true;
    }
    return false;
}

static void render_raw_html_unsafe(mdm_ctx *r, const char *text, size_t size)
{
    /* md4c leaves NUL bytes inside inline raw HTML spans as-is (raw HTML
     * blocks already arrive split by MD_TEXT_NULLCHAR). Replace them with
     * U+FFFD before the tag filter sees the bytes. */
    if (UNEXPECTED(memchr(text, '\0', size) != NULL)) {
        smart_str clean = {0};
        mdparser_md4c_append_nul_replaced(&clean, text, size);
        if (!mdparser_md4c_oom_pending()) {
            render_raw_html_unsafe(r, ZSTR_VAL(clean.s), ZSTR_LEN(clean.s));
        }
        smart_str_free(&clean);
        return;
    }
    if (!(r->render_opts & MDPARSER_RF_TAGFILTER)) {
        out_append(r, text, size);
        return;
    }
    size_t beg = 0, i = 0;
    while (i < size && !mdparser_md4c_oom_pending()) {
        const char *lt = memchr(text + i, '<', size - i);
        if (!lt) {
            break;
        }
        i = (size_t)(lt - text);
        const char *name = lt + 1;
        size_t avail = size - i - 1;
        if (avail > 0 && name[0] == '/') { name++; avail--; }
        if (mdm_tagfilter_blocked(name, avail)) {
            if (i > beg) out_append(r, text + beg, i - beg);
            OUT_LIT(r, "&lt;");
            i++;
            beg = i;
            continue;
        }
        i++;
    }
    if (size > beg && !mdparser_md4c_oom_pending()) {
        out_append(r, text + beg, size - beg);
    }
}

/* Emit raw HTML text per the current safety posture. */
static void render_raw_html(mdm_ctx *r, const char *text, size_t size)
{
    if (r->render_opts & MDPARSER_RF_UNSAFE)
        render_raw_html_unsafe(r, text, size);
    else
        mdm_escape_html(r, text, size);  /* safe: escape it */
}

/* ===================================================================
 * SmartyPants (smart option), applied to MD_TEXT_NORMAL runs
 * =================================================================== */

static bool mdm_is_left_quote_context(unsigned char before)
{
    return before == 0 || before == ' ' || before == '\t' || before == '\n'
        || before == '\r' || before == '\f' || before == '(' || before == '['
        || before == '{' || before == '<' || before == '"' || before == '\'';
}

/* Unicode White_Space members above U+007F (Zs category + line/paragraph
 * separators). Quote direction must treat these as left context, but
 * prev_char only carries one byte, so a trailing multibyte space would
 * otherwise present its 0x80-0xBF tail byte and read as right context. */
static bool mdm_is_unicode_space(unsigned cp)
{
    switch (cp) {
        case 0x00A0: case 0x1680:
        case 0x2000: case 0x2001: case 0x2002: case 0x2003:
        case 0x2004: case 0x2005: case 0x2006: case 0x2007:
        case 0x2008: case 0x2009: case 0x200A:
        case 0x2028: case 0x2029: case 0x202F: case 0x205F:
        case 0x3000:
            return true;
        default:
            return false;
    }
}

/* Quote-context byte for the trailing codepoint of a just-emitted run. For
 * ASCII the byte is the context directly. For a trailing multibyte sequence
 * the raw tail byte (0x80-0xBF) always reads as right context, which is right
 * for letters/symbols but wrong for Unicode spaces; decode the final
 * codepoint and map those to ' ' so a following quote still opens. */
static unsigned char mdm_trailing_quote_char(const char *p, size_t n)
{
    if (n == 0) return 0;
    unsigned char last = (unsigned char)p[n - 1];
    /* HTML escaping renders a trailing verbatim NUL as U+FFFD. */
    if (last == 0) return 0x80;
    if (last < 0x80) return last;
    size_t i = n - 1;
    while (i > 0 && ((unsigned char)p[i] & 0xC0) == 0x80) i--;
    unsigned char lead = (unsigned char)p[i];
    size_t seqlen = n - i;
    unsigned cp = 0;
    if ((lead & 0xE0) == 0xC0 && seqlen >= 2)
        cp = ((lead & 0x1Fu) << 6) | ((unsigned char)p[i + 1] & 0x3Fu);
    else if ((lead & 0xF0) == 0xE0 && seqlen >= 3)
        cp = ((lead & 0x0Fu) << 12) | (((unsigned char)p[i + 1] & 0x3Fu) << 6)
            | ((unsigned char)p[i + 2] & 0x3Fu);
    else if ((lead & 0xF8) == 0xF0 && seqlen >= 4)
        cp = ((lead & 0x07u) << 18) | (((unsigned char)p[i + 1] & 0x3Fu) << 12)
            | (((unsigned char)p[i + 2] & 0x3Fu) << 6) | ((unsigned char)p[i + 3] & 0x3Fu);
    /* U+200B (ZWSP) is category Cf, not White_Space. Treat it as left quote
     * context so a quote after a zero-width space still opens (common in
     * copied text). toInlineHtml's block-suppression sentinel is ASCII ';',
     * handled separately in render_text. */
    if (cp == 0x200B) return ' ';
    return mdm_is_unicode_space(cp) ? ' ' : last;
}

static unsigned char mdm_codepoint_quote_char(unsigned cp)
{
    if (cp == 0 || cp > 0x10ffff || (cp >= 0xd800 && cp <= 0xdfff))
        return 0x80;  /* rendered U+FFFD is right context */
    if (cp < 0x80)
        return (unsigned char)cp;
    if (cp == 0x200B || mdm_is_unicode_space(cp))
        return ' ';
    return 0x80;
}

/* Render `data` as normal text with smart-punctuation transforms.
 * Anything not transformed is HTML-escaped. */
/* XOR makes a marker a zero byte; the zero-byte check is byte-order
 * independent. Only skip chunks that have no possible marker. */
static zend_always_inline bool mdm_smart_chunk_has_marker(uint64_t bytes)
{
    const uint64_t lo = UINT64_C(0x0101010101010101);
    const uint64_t hi = UINT64_C(0x8080808080808080);
    uint64_t a = bytes ^ (lo * (unsigned char)'"');
    uint64_t b = bytes ^ (lo * (unsigned char)'\'');
    uint64_t c = bytes ^ (lo * (unsigned char)'-');
    uint64_t d = bytes ^ (lo * (unsigned char)'.');
    return ((((a - lo) & ~a) | ((b - lo) & ~b)
           | ((c - lo) & ~c) | ((d - lo) & ~d)) & hi) != 0;
}

static void render_smart(mdm_ctx *r, const char *data, size_t size)
{
    size_t i = 0;
    while (i < size && !mdparser_md4c_oom_pending()) {
        char c = data[i];
        if (c == '-' && i + 1 < size && data[i + 1] == '-') {
            size_t n = 0;
            while (i + n < size && data[i + n] == '-') n++;
            int en = 0, em = 0;
            if (n % 3 == 0)       { em = (int)(n / 3); }
            else if (n % 2 == 0)  { en = (int)(n / 2); }
            else if (n % 3 == 2)  { en = 1; em = (int)((n - 2) / 3); }
            else                  { en = 2; em = (int)((n - 4) / 3); }
            for (int k = 0; k < em && !mdparser_md4c_oom_pending(); k++) mdm_append_codepoint(r, 0x2014); /* em dash */
            for (int k = 0; k < en && !mdparser_md4c_oom_pending(); k++) mdm_append_codepoint(r, 0x2013); /* en dash */
            r->prev_char = '-';
            i += n;
            continue;
        }
        if (c == '.' && i + 2 < size && data[i + 1] == '.' && data[i + 2] == '.') {
            mdm_append_codepoint(r, 0x2026); /* ellipsis */
            r->prev_char = '.';
            i += 3;
            continue;
        }
        if (c == '"') {
            mdm_append_codepoint(r, mdm_is_left_quote_context(r->prev_char) ? 0x201C : 0x201D);
            r->prev_char = '"';
            i++;
            continue;
        }
        if (c == '\'') {
            mdm_append_codepoint(r, mdm_is_left_quote_context(r->prev_char) ? 0x2018 : 0x2019);
            r->prev_char = '\'';
            i++;
            continue;
        }
        /* Plain run up to the next transformable char; HTML-escape it. */
        size_t beg = i;
        while (i < size) {
            if (size - i >= sizeof(uint64_t)) {
                uint64_t bytes;
                memcpy(&bytes, data + i, sizeof(bytes));
                if (!mdm_smart_chunk_has_marker(bytes)) {
                    i += sizeof(bytes);
                    continue;
                }
            }
            char d = data[i];
            if (d == '"' || d == '\'') break;
            if (d == '-' && i + 1 < size && data[i + 1] == '-') break;
            if (d == '.' && i + 2 < size && data[i + 1] == '.' && data[i + 2] == '.') break;
            i++;
        }
        if (i > beg) {
            mdm_escape_html(r, data + beg, i - beg);
            r->prev_char = mdm_trailing_quote_char(data + beg, i - beg);
        }
    }
}

/* ===================================================================
 * md4c callbacks
 * =================================================================== */

static void render_ol_open(mdm_ctx *r, const MD_BLOCK_OL_DETAIL *d)
{
    if (d->start == 1) { OUT_LIT(r, "<ol>\n"); return; }
    OUT_LIT(r, "<ol start=\"");
    smart_str_append_unsigned(r->cur, d->start);
    OUT_LIT(r, "\">\n");
}

static void render_li_open(mdm_ctx *r, const MD_BLOCK_LI_DETAIL *d)
{
    if (d->is_task) {
        OUT_LIT(r, "<li class=\"task-list-item\"><input type=\"checkbox\" class=\"task-list-item-checkbox\" disabled");
        if (d->task_mark == 'x' || d->task_mark == 'X') OUT_LIT(r, " checked");
        OUT_LIT(r, " />");
    } else {
        OUT_LIT(r, "<li>");
    }
}

/* Return the closing bracket of a valid IPv6 host, not a bracket in the
 * path, query, or fragment. Recognize scheme-relative URLs and userinfo. */
static const char *mdm_ipv6_host_end(const char *url, const char *open, const char *end)
{
    const char *authority = url;
    if (open - url < 2 || url[0] != '/' || url[1] != '/') {
        const char *p = url;
        if (p == open || ((unsigned char)*p | 0x20) < 'a'
            || ((unsigned char)*p | 0x20) > 'z') {
            return NULL;
        }
        for (p++; p < open && *p != ':'; p++) {
            unsigned char lower = (unsigned char)*p | 0x20;
            if (!(lower >= 'a' && lower <= 'z') && !(*p >= '0' && *p <= '9')
                && *p != '+' && *p != '-' && *p != '.') {
                return NULL;
            }
        }
        if (open - p < 3 || p[1] != '/' || p[2] != '/') {
            return NULL;
        }
        authority = p + 1;
    }
    authority += 2;
    if (authority != open) {
        if (open[-1] != '@') {
            return NULL;
        }
        for (const char *p = authority; p < open - 1; p++) {
            if (*p == '/' || *p == '?' || *p == '#' || *p == '@' || *p == ']') {
                return NULL;
            }
        }
    }

    char literal[46]; /* Longest IPv6 text is 45 bytes with an IPv4 tail. */
    size_t available = (size_t)(end - open - 1);
    const char *close = memchr(open + 1, ']', available < sizeof(literal) ? available : sizeof(literal));
    if (close == NULL) {
        return NULL;
    }
    size_t len = (size_t)(close - open - 1);
    if (memchr(open + 1, '\0', len) != NULL) {
        return NULL;
    }
    memcpy(literal, open + 1, len);
    literal[len] = '\0';
    unsigned char address[16];
    if (inet_pton(AF_INET6, literal, address) != 1) {
        return NULL;
    }

    const char *tail = close + 1;
    if (tail < end && *tail == ':') {
        for (tail++; tail < end && *tail >= '0' && *tail <= '9'; tail++) {}
    }
    if (tail < end && *tail != '/' && *tail != '?' && *tail != '#') {
        return NULL;
    }
    return close;
}

/* Apply the existing scheme filter, then escape the URL except for brackets
 * delimiting a verified IPv6 host. This is shared by href and src. */
static void render_decoded_url(mdm_ctx *r, const char *p, size_t n, bool image_context)
{
    bool safe = !(r->render_opts & MDPARSER_RF_UNSAFE);
    if (n == 0 || (safe && !mdm_url_is_safe(p, n, image_context))) {
        return;
    }
    const char *open = memchr(p, '[', n);
    const char *close = open ? mdm_ipv6_host_end(p, open, p + n) : NULL;
    if (close == NULL) {
        mdm_escape_url(r, p, n);
    } else {
        mdm_escape_url(r, p, (size_t)(open - p));
        out_append(r, open, (size_t)(close - open + 1));
        mdm_escape_url(r, close + 1, (size_t)(p + n - close - 1));
    }
}

static bool mdm_is_source_sentinel(const mdm_ctx *r, const char *p)
{
    if (p == NULL) return false;
    uintptr_t address = (uintptr_t)p;
    uintptr_t begin = (uintptr_t)r->src_begin;
    uintptr_t end = (uintptr_t)r->src_end;
    return address >= begin && address < end && *p == ';'
        && (address == begin || p[-1] == '\n');
}

static bool mdm_is_inline_sentinel(const mdm_ctx *r, const MD_ATTRIBUTE *attr,
    const char *p)
{
    if (*p != ';') return false;
    if (p > attr->text) return p[-1] == '\n';
    return mdm_is_source_sentinel(r, attr->source_text);
}

static bool mdm_attr_has_inline_sentinel(const mdm_ctx *r, const MD_ATTRIBUTE *attr)
{
    if (!(r->render_opts & MDPARSER_RF_INLINE_SENTINEL) || attr->text == NULL)
        return false;

    for (MD_SIZE i = 0; i < attr->size; i++) {
        if (mdm_is_inline_sentinel(r, attr, attr->text + i)) return true;
    }
    return false;
}

static void mdm_attr_view_without_sentinel(mdparser_md4c_attr_view *view,
    const mdm_ctx *r, const MD_ATTRIBUTE *attr)
{
    memset(view, 0, sizeof(*view));
    for (int i = 0; attr->substr_offsets[i] < attr->size
        && !mdparser_md4c_oom_pending(); i++) {
        MD_TEXTTYPE type = attr->substr_types[i];
        MD_OFFSET off = attr->substr_offsets[i];
        MD_SIZE sz = attr->substr_offsets[i + 1] - off;
        const char *text = attr->text + off;

        if (type == MD_TEXT_ENTITY) {
            mdparser_md4c_decode_entity(&view->storage, text, sz);
        } else if (type == MD_TEXT_NULLCHAR) {
            mdparser_md4c_append_cp(&view->storage, 0xFFFD);
        } else {
            MD_SIZE run = 0;
            for (MD_SIZE j = 0; j < sz; j++) {
                if (mdm_is_inline_sentinel(r, attr, text + j)) {
                    smart_str_appendl(&view->storage, text + run, j - run);
                    run = j + 1;
                }
            }
            smart_str_appendl(&view->storage, text + run, sz - run);
        }
    }
    view->text = view->storage.s ? ZSTR_VAL(view->storage.s) : "";
    view->size = view->storage.s ? ZSTR_LEN(view->storage.s) : 0;
}

static void mdm_attr_view_init(mdm_ctx *r, mdparser_md4c_attr_view *view,
    const MD_ATTRIBUTE *attr)
{
    if (mdm_attr_has_inline_sentinel(r, attr))
        mdm_attr_view_without_sentinel(view, r, attr);
    else
        mdparser_md4c_attr_view_init(view, attr);
}

/* Decode an attribute URL to raw bytes, then emit it safely. */
static void render_url_value(mdm_ctx *r, const MD_ATTRIBUTE *attr, bool image_context)
{
    mdparser_md4c_attr_view value;
    mdm_attr_view_init(r, &value, attr);
    render_decoded_url(r, value.text, value.size, image_context);
    mdparser_md4c_attr_view_destroy(&value);
}

/* Render an MD_ATTRIBUTE (code-fence lang, link/image title) HTML-escaped:
 * entities are decoded then re-escaped, NULs replaced. URLs go through
 * render_url_value instead, which runs the scheme filter. */
static void render_attribute(mdm_ctx *r, const MD_ATTRIBUTE *attr)
{
    if (mdm_attr_has_inline_sentinel(r, attr)) {
        mdparser_md4c_attr_view value;
        mdm_attr_view_without_sentinel(&value, r, attr);
        mdm_escape_html(r, value.text, value.size);
        mdparser_md4c_attr_view_destroy(&value);
        return;
    }

    for (int i = 0; attr->substr_offsets[i] < attr->size
        && !mdparser_md4c_oom_pending(); i++) {
        MD_TEXTTYPE type = attr->substr_types[i];
        MD_OFFSET off = attr->substr_offsets[i];
        MD_SIZE sz = attr->substr_offsets[i + 1] - off;
        const char *text = attr->text + off;
        switch (type) {
            case MD_TEXT_NULLCHAR: mdm_append_codepoint(r, 0x0000); break;
            case MD_TEXT_ENTITY:   render_entity(r, text, sz); break;
            default:               mdm_escape_html(r, text, sz); break;
        }
    }
}

static void render_code_open(mdm_ctx *r, const MD_BLOCK_CODE_DETAIL *d)
{
    OUT_LIT(r, "<pre><code");
    if (d->lang.text != NULL) {
        /* Prefix and token decisions must use entity-decoded bytes. HTML class
         * tokens split on ASCII whitespace; decoded NBSP remains in the token. */
        mdparser_md4c_attr_view lang;
        mdparser_md4c_attr_view_init(&lang, &d->lang);
        size_t token_size = 0;
        while (token_size < lang.size) {
            unsigned char ch = (unsigned char)lang.text[token_size];
            if (ch == 0x09 || ch == 0x0a || ch == 0x0c || ch == 0x0d || ch == 0x20)
                break;
            token_size++;
        }
        OUT_LIT(r, " class=\"");
        if (token_size < 9 || strncmp(lang.text, "language-", 9) != 0)
            OUT_LIT(r, "language-");
        mdm_escape_html(r, lang.text, token_size);
        OUT_LIT(r, "\"");
        mdparser_md4c_attr_view_destroy(&lang);
    }
    OUT_LIT(r, ">");
}

static void render_td_open(mdm_ctx *r, bool is_th, const MD_BLOCK_TD_DETAIL *d)
{
    static const struct { const char *s; size_t len; } cell_tags[2][4] = {
        {
            { "<td>", sizeof("<td>") - 1 },
            { "<td align=\"left\">", sizeof("<td align=\"left\">") - 1 },
            { "<td align=\"center\">", sizeof("<td align=\"center\">") - 1 },
            { "<td align=\"right\">", sizeof("<td align=\"right\">") - 1 },
        },
        {
            { "<th>", sizeof("<th>") - 1 },
            { "<th align=\"left\">", sizeof("<th align=\"left\">") - 1 },
            { "<th align=\"center\">", sizeof("<th align=\"center\">") - 1 },
            { "<th align=\"right\">", sizeof("<th align=\"right\">") - 1 },
        },
    };
    unsigned aidx = 0;
    switch (d->align) {
        case MD_ALIGN_LEFT:   aidx = 1; break;
        case MD_ALIGN_CENTER: aidx = 2; break;
        case MD_ALIGN_RIGHT:  aidx = 3; break;
        default:              aidx = 0; break;
    }
    const unsigned row = is_th ? 1 : 0;
    out_append(r, cell_tags[row][aidx].s, cell_tags[row][aidx].len);
}

/* Emit `<a` + nofollow (if applicable) + optional class + `href="` + decoded
 * URL, decoding the attribute once so both the fragment-nofollow exception
 * and the scheme filter see entity-decoded bytes (md4c hands them out
 * entity-undecoded, so `&#35;section` and `javascript&colon;` would otherwise
 * dodge the respective checks). */
static void render_link_open(mdm_ctx *r, const MD_ATTRIBUTE *attr,
    bool is_wikilink)
{
    mdparser_md4c_attr_view href;
    mdm_attr_view_init(r, &href, attr);

    if (UNEXPECTED(r->render_opts & MDPARSER_RF_NOFOLLOW)) {
        /* Fragment-only anchors (href="#...") are in-document links: skip nofollow.
         * Trim the same leading C0/space bytes the scheme filter skips so
         * `[x]( #section)` still counts as a fragment. */
        size_t frag_i = 0;
        while (frag_i < href.size && (unsigned char)href.text[frag_i] <= 0x20) {
            frag_i++;
        }
        bool fragment = frag_i < href.size && href.text[frag_i] == '#';
        if (!fragment) {
            if (is_wikilink) {
                OUT_LIT(r, "<a rel=\"nofollow noopener noreferrer\" class=\"wikilink\" href=\"");
            } else {
                OUT_LIT(r, "<a rel=\"nofollow noopener noreferrer\" href=\"");
            }
        } else if (is_wikilink) {
            OUT_LIT(r, "<a class=\"wikilink\" href=\"");
        } else {
            OUT_LIT(r, "<a href=\"");
        }
    } else if (UNEXPECTED(is_wikilink)) {
        OUT_LIT(r, "<a class=\"wikilink\" href=\"");
    } else {
        OUT_LIT(r, "<a href=\"");
    }
    /* Link context: data: URLs are rejected (no navigable data: documents). */
    render_decoded_url(r, href.text, href.size, false);
    mdparser_md4c_attr_view_destroy(&href);
}

static void render_a_open(mdm_ctx *r, const MD_SPAN_A_DETAIL *d)
{
    render_link_open(r, &d->href, false);
    if (d->title.text != NULL) {
        OUT_LIT(r, "\" title=\"");
        render_attribute(r, &d->title);
    }
    OUT_LIT(r, "\">");
}

/* Wiki-link targets take the same decode -> scheme-filter -> percent-escape
 * path as <a href>, so [[javascript:alert(1)]] can't emit a live link. */
static void render_wikilink_open(mdm_ctx *r, const MD_SPAN_WIKILINK_DETAIL *d)
{
    render_link_open(r, &d->target, true);
    OUT_LIT(r, "\">");
}

static void render_img_open(mdm_ctx *r, const MD_SPAN_IMG_DETAIL *d)
{
    OUT_LIT(r, "<img src=\"");
    /* Image context: data:image/{gif,png,jpeg,webp} permitted. */
    render_url_value(r, &d->src, true);
    OUT_LIT(r, "\" alt=\"");
}

static void render_img_close(mdm_ctx *r, const MD_SPAN_IMG_DETAIL *d)
{
    if (d->title.text != NULL) {
        OUT_LIT(r, "\" title=\"");
        render_attribute(r, &d->title);
    }
    OUT_LIT(r, "\" />");
}

/* md4c-html convention: <div class="admonition-TYPE"><p class="admonition-title">TYPE</p>.
 * TYPE is one of note/tip/important/warning/caution (entity-resolved, escaped). */
static void render_admonition_open(mdm_ctx *r, const MD_BLOCK_ADMONITION_DETAIL *d)
{
    mdparser_md4c_attr_view type;
    mdparser_md4c_attr_view_init(&type, &d->type);
    OUT_LIT(r, "<div class=\"admonition-");
    mdm_escape_html(r, type.text, type.size);
    OUT_LIT(r, "\">\n<p class=\"admonition-title\">");
    mdm_escape_html(r, type.text, type.size);
    OUT_LIT(r, "</p>\n");
    mdparser_md4c_attr_view_destroy(&type);
}

static void mdm_emit_heading_open(mdm_ctx *r, int level)
{
    static const char h_open[6][5] = {
        "<h1>", "<h2>", "<h3>", "<h4>", "<h5>", "<h6>"
    };
    if (EXPECTED(level >= 1 && level <= 6)) {
        out_append(r, h_open[level - 1], 4);
    } else {
        OUT_LIT(r, "<h");
        smart_str_append_unsigned(r->cur, (zend_ulong)level);
        OUT_LIT(r, ">");
    }
}

static void mdm_emit_heading_open_id(mdm_ctx *r, int level)
{
    static const char h_open_id[6][22] = {
        "<h1 id=\"user-content-", "<h2 id=\"user-content-",
        "<h3 id=\"user-content-", "<h4 id=\"user-content-",
        "<h5 id=\"user-content-", "<h6 id=\"user-content-"
    };
    if (EXPECTED(level >= 1 && level <= 6)) {
        out_append(r, h_open_id[level - 1], 21);
    } else {
        OUT_LIT(r, "<h");
        smart_str_append_unsigned(r->cur, (zend_ulong)level);
        OUT_LIT(r, " id=\"user-content-");
    }
}

static void mdm_emit_heading_close(mdm_ctx *r, int level)
{
    static const char h_close[6][7] = {
        "</h1>\n", "</h2>\n", "</h3>\n", "</h4>\n", "</h5>\n", "</h6>\n"
    };
    if (EXPECTED(level >= 1 && level <= 6)) {
        out_append(r, h_close[level - 1], 6);
    } else {
        OUT_LIT(r, "</h");
        smart_str_append_unsigned(r->cur, (zend_ulong)level);
        OUT_LIT(r, ">\n");
    }
}

static int render_enter_block(MD_BLOCKTYPE type, void *detail, void *userdata)
{
    mdm_ctx *r = (mdm_ctx *)userdata;
    out_cr(r);
    /* A new block starts a fresh SmartyPants quote context; otherwise the
     * previous block's trailing character bleeds in and a leading quote
     * renders as a closing quote (e.g. a paragraph that opens with "..."). */
    r->prev_char = 0;
    switch (type) {
        case MD_BLOCK_DOC: break;
        case MD_BLOCK_QUOTE: OUT_LIT(r, "<blockquote>\n"); break;
        case MD_BLOCK_UL: OUT_LIT(r, "<ul>\n"); break;
        case MD_BLOCK_OL: render_ol_open(r, (MD_BLOCK_OL_DETAIL *)detail); break;
        case MD_BLOCK_LI: render_li_open(r, (MD_BLOCK_LI_DETAIL *)detail); break;
        case MD_BLOCK_HR: OUT_LIT(r, "<hr />\n"); break;
        case MD_BLOCK_BLANK: break;
        case MD_BLOCK_H:
            r->heading_level = ((MD_BLOCK_H_DETAIL *)detail)->level;
            if (r->render_opts & MDPARSER_RF_HEADING_ANCHORS) {
                /* Buffer the heading's inner HTML + plain text; emit the
                 * full tag with id="slug" on leave. */
                r->in_heading = true;
                if (r->heading_html.s) ZSTR_LEN(r->heading_html.s) = 0;
                if (r->heading_text.s) ZSTR_LEN(r->heading_text.s) = 0;
                r->cur = &r->heading_html;
            } else {
                mdm_emit_heading_open(r, r->heading_level);
            }
            break;
        case MD_BLOCK_CODE: render_code_open(r, (MD_BLOCK_CODE_DETAIL *)detail); break;
        case MD_BLOCK_HTML: break;
        case MD_BLOCK_P:
            if (EXPECTED(!(r->render_opts & MDPARSER_RF_INLINE_SENTINEL))) {
                OUT_LIT(r, "<p>");
            }
            break;
        case MD_BLOCK_TABLE: OUT_LIT(r, "<table>\n"); break;
        case MD_BLOCK_THEAD: OUT_LIT(r, "<thead>\n"); break;
        case MD_BLOCK_TBODY: OUT_LIT(r, "<tbody>\n"); break;
        case MD_BLOCK_TR: OUT_LIT(r, "<tr>\n"); break;
        case MD_BLOCK_TH: render_td_open(r, true, (MD_BLOCK_TD_DETAIL *)detail); break;
        case MD_BLOCK_TD: render_td_open(r, false, (MD_BLOCK_TD_DETAIL *)detail); break;
        case MD_BLOCK_FOOTNOTE_DEF_SECTION:
            OUT_LIT(r, "<section class=\"footnotes\">\n<ol>\n");
            break;
        case MD_BLOCK_FOOTNOTE_DEF:
            OUT_LIT(r, "<li id=\"fn-");
            smart_str_append_unsigned(r->cur,
                ((MD_BLOCK_FOOTNOTE_DEF_DETAIL *)detail)->id);
            OUT_LIT(r, "\">\n");
            break;
        case MD_BLOCK_ADMONITION:
            render_admonition_open(r, (MD_BLOCK_ADMONITION_DETAIL *)detail);
            break;
        default: break;
    }
    return mdparser_md4c_cb_status(0);
}

static int render_leave_block(MD_BLOCKTYPE type, void *detail, void *userdata)
{
    mdm_ctx *r = (mdm_ctx *)userdata;
    switch (type) {
        case MD_BLOCK_DOC: break;
        case MD_BLOCK_QUOTE: OUT_LIT(r, "</blockquote>\n"); break;
        case MD_BLOCK_UL: OUT_LIT(r, "</ul>\n"); break;
        case MD_BLOCK_OL: OUT_LIT(r, "</ol>\n"); break;
        case MD_BLOCK_LI: OUT_LIT(r, "</li>\n"); break;
        case MD_BLOCK_HR: break;
        case MD_BLOCK_BLANK: break;
        case MD_BLOCK_H:
            if (r->in_heading) {
                r->in_heading = false;
                r->cur = &r->main;
                mdm_slugify_into(&r->slug_buf,
                    r->heading_text.s ? ZSTR_VAL(r->heading_text.s) : "",
                    r->heading_text.s ? ZSTR_LEN(r->heading_text.s) : 0);
                /* Free large heading buffers immediately so peak memory stays
                 * bounded by main rather than main + last heading. */
                if (r->heading_text.a > 4096) smart_str_free(&r->heading_text);
                else if (r->heading_text.s) ZSTR_LEN(r->heading_text.s) = 0;

                size_t slug_len = 0;
                const char *slug = mdm_slug_unique_str(&r->slugs,
                    r->slug_buf.s ? ZSTR_VAL(r->slug_buf.s) : "",
                    r->slug_buf.s ? ZSTR_LEN(r->slug_buf.s) : 0,
                    &slug_len);
                if (r->slug_buf.a > 4096) smart_str_free(&r->slug_buf);
                else if (r->slug_buf.s) ZSTR_LEN(r->slug_buf.s) = 0;

                if (slug_len > 0) {
                    mdm_emit_heading_open_id(r, r->heading_level);
                    mdm_escape_html(r, slug, slug_len);
                    OUT_LIT(r, "\">");
                } else {
                    mdm_emit_heading_open(r, r->heading_level);
                }
                if (!mdparser_md4c_oom_pending()
                    && r->heading_html.s && ZSTR_LEN(r->heading_html.s) > 0) {
                    out_append(r, ZSTR_VAL(r->heading_html.s), ZSTR_LEN(r->heading_html.s));
                }
                if (r->heading_html.a > 4096) smart_str_free(&r->heading_html);
                else if (r->heading_html.s) ZSTR_LEN(r->heading_html.s) = 0;

                mdm_emit_heading_close(r, r->heading_level);
            } else {
                mdm_emit_heading_close(r, r->heading_level);
            }
            break;
        case MD_BLOCK_CODE: OUT_LIT(r, "</code></pre>\n"); break;
        case MD_BLOCK_HTML: break;
        case MD_BLOCK_P:
            if (EXPECTED(!(r->render_opts & MDPARSER_RF_INLINE_SENTINEL))) {
                OUT_LIT(r, "</p>\n");
            }
            break;
        case MD_BLOCK_TABLE: OUT_LIT(r, "</table>\n"); break;
        case MD_BLOCK_THEAD: OUT_LIT(r, "</thead>\n"); break;
        case MD_BLOCK_TBODY: OUT_LIT(r, "</tbody>\n"); break;
        case MD_BLOCK_TR: OUT_LIT(r, "</tr>\n"); break;
        case MD_BLOCK_TH: OUT_LIT(r, "</th>\n"); break;
        case MD_BLOCK_TD: OUT_LIT(r, "</td>\n"); break;
        case MD_BLOCK_FOOTNOTE_DEF_SECTION:
            OUT_LIT(r, "</ol>\n</section>\n");
            break;
        case MD_BLOCK_FOOTNOTE_DEF: {
            const MD_BLOCK_FOOTNOTE_DEF_DETAIL *d = detail;
            for (unsigned ref = 1; ref <= d->ref_count
                && !mdparser_md4c_oom_pending(); ref++) {
                if (ref > 1) OUT_LIT(r, " ");
                OUT_LIT(r, "<a href=\"#fnref-");
                smart_str_append_unsigned(r->cur, d->id);
                smart_str_appendc(r->cur, '-');
                smart_str_append_unsigned(r->cur, ref);
                OUT_LIT(r, "\" class=\"footnote-backref\">&#8617;</a>");
            }
            OUT_LIT(r, "\n</li>\n");
            break;
        }
        case MD_BLOCK_ADMONITION: OUT_LIT(r, "</div>\n"); break;
        default: break;
    }
    return mdparser_md4c_cb_status(0);
}

static int render_enter_span(MD_SPANTYPE type, void *detail, void *userdata)
{
    mdm_ctx *r = (mdm_ctx *)userdata;
    if (type == MD_SPAN_WIKILINK && !r->wikilinks_enabled) return 0;
    int inside_img = (r->image_nesting_level > 0);
    if (type == MD_SPAN_IMG) r->image_nesting_level++;
    if (inside_img) return 0;
    switch (type) {
        case MD_SPAN_EM: OUT_LIT(r, "<em>"); break;
        case MD_SPAN_STRONG: OUT_LIT(r, "<strong>"); break;
        case MD_SPAN_U: OUT_LIT(r, "<u>"); break;
        case MD_SPAN_A: render_a_open(r, (MD_SPAN_A_DETAIL *)detail); break;
        case MD_SPAN_IMG: render_img_open(r, (MD_SPAN_IMG_DETAIL *)detail); break;
        case MD_SPAN_CODE: OUT_LIT(r, "<code>"); break;
        case MD_SPAN_DEL: OUT_LIT(r, "<del>"); break;
        case MD_SPAN_INS: OUT_LIT(r, "<ins>"); break;
        case MD_SPAN_SUPERSCRIPT: OUT_LIT(r, "<sup>"); break;
        case MD_SPAN_SUBSCRIPT: OUT_LIT(r, "<sub>"); break;
        case MD_SPAN_MARK: OUT_LIT(r, "<mark>"); break;
        case MD_SPAN_SPOILER: OUT_LIT(r, "<span class=\"spoiler\">"); break;
        case MD_SPAN_LATEXMATH: OUT_LIT(r, "<span class=\"math\">"); break;
        case MD_SPAN_LATEXMATH_DISPLAY: OUT_LIT(r, "<span class=\"math display\">"); break;
        case MD_SPAN_WIKILINK: render_wikilink_open(r, (MD_SPAN_WIKILINK_DETAIL *)detail); break;
        case MD_SPAN_FOOTNOTE_REF: {
            const MD_SPAN_FOOTNOTE_REF_DETAIL *d = detail;
            OUT_LIT(r, "<sup><a href=\"#fn-");
            smart_str_append_unsigned(r->cur, d->id);
            OUT_LIT(r, "\" id=\"fnref-");
            smart_str_append_unsigned(r->cur, d->id);
            smart_str_appendc(r->cur, '-');
            smart_str_append_unsigned(r->cur, d->ref_id);
            OUT_LIT(r, "\">");
            smart_str_append_unsigned(r->cur, d->id);
            OUT_LIT(r, "</a></sup>");
            break;
        }
        default: break;
    }
    return mdparser_md4c_cb_status(0);
}

static int render_leave_span(MD_SPANTYPE type, void *detail, void *userdata)
{
    mdm_ctx *r = (mdm_ctx *)userdata;
    if (type == MD_SPAN_WIKILINK && !r->wikilinks_enabled) return 0;
    if (type == MD_SPAN_IMG) r->image_nesting_level--;
    if (r->image_nesting_level > 0) return 0;
    switch (type) {
        case MD_SPAN_EM: OUT_LIT(r, "</em>"); break;
        case MD_SPAN_STRONG: OUT_LIT(r, "</strong>"); break;
        case MD_SPAN_U: OUT_LIT(r, "</u>"); break;
        case MD_SPAN_A: OUT_LIT(r, "</a>"); break;
        case MD_SPAN_IMG: render_img_close(r, (MD_SPAN_IMG_DETAIL *)detail); break;
        case MD_SPAN_CODE: OUT_LIT(r, "</code>"); break;
        case MD_SPAN_DEL: OUT_LIT(r, "</del>"); break;
        case MD_SPAN_INS: OUT_LIT(r, "</ins>"); break;
        case MD_SPAN_SUPERSCRIPT: OUT_LIT(r, "</sup>"); break;
        case MD_SPAN_SUBSCRIPT: OUT_LIT(r, "</sub>"); break;
        case MD_SPAN_MARK: OUT_LIT(r, "</mark>"); break;
        case MD_SPAN_SPOILER:
        case MD_SPAN_LATEXMATH:
        case MD_SPAN_LATEXMATH_DISPLAY: OUT_LIT(r, "</span>"); break;
        case MD_SPAN_WIKILINK: OUT_LIT(r, "</a>"); break;
        default: break;
    }
    return mdparser_md4c_cb_status(0);
}

static int render_text(MD_TEXTTYPE type, const char *text, MD_SIZE size, void *userdata)
{
    mdm_ctx *r = (mdm_ctx *)userdata;

    /* toInlineHtml normalizes its input so every physical line begins with one
     * ASCII ';' sentinel; consume it here rather than scrubbing the output.
     * The source position is the line-start signal, because a verbatim span
     * that swallows a line break emits no MD_TEXT_BR|SOFTBR, and md4c's own
     * literal chunks fall outside the source buffer where no sentinel can
     * live. Only normal text seeds the SmartyPants quote context. */
    if ((r->render_opts & MDPARSER_RF_INLINE_SENTINEL) && size > 0
        && mdm_is_source_sentinel(r, text)) {
        text++;
        size--;
        if (type == MD_TEXT_NORMAL) r->prev_char = ' ';
        if (size == 0) return 0;
    }

    /* While buffering a heading, also accumulate plain text for the slug.
     * Entities are decoded to their raw bytes so `# &copy;` slugs the same
     * as a literal `# ©` (otherwise the heading would get no id at all). */
    if (UNEXPECTED(r->in_heading)) {
        if (type == MD_TEXT_NORMAL || type == MD_TEXT_CODE ||
            type == MD_TEXT_LATEXMATH)
            smart_str_appendl(&r->heading_text, text, size);
        else if (type == MD_TEXT_ENTITY)
            mdparser_md4c_decode_entity(&r->heading_text, text, size);
        else if (type == MD_TEXT_NULLCHAR)
            mdparser_md4c_append_cp(&r->heading_text, 0xFFFD);
        else if (type == MD_TEXT_SOFTBR || type == MD_TEXT_BR)
            smart_str_appendc(&r->heading_text, ' ');
    }

    switch (type) {
        case MD_TEXT_NULLCHAR:
            /* Match the quote context of a literal or entity-decoded U+FFFD. */
            mdm_append_codepoint(r, 0xFFFD);
            r->prev_char = mdm_codepoint_quote_char(0xFFFD);
            break;
        case MD_TEXT_BR:
            if (r->image_nesting_level > 0) OUT_LIT(r, " ");
            else OUT_LIT(r, "<br />\n");
            r->prev_char = 0;
            break;
        case MD_TEXT_SOFTBR:
            if (r->image_nesting_level > 0) OUT_LIT(r, " ");
            else if (r->render_opts & MDPARSER_RF_NOBREAKS) OUT_LIT(r, " ");
            else OUT_LIT(r, "\n");
            r->prev_char = 0;
            break;
        case MD_TEXT_HTML:
            if (r->image_nesting_level > 0) mdm_escape_html(r, text, size);
            else render_raw_html(r, text, size);
            break;
        case MD_TEXT_ENTITY: {
            unsigned cp = render_entity(r, text, size);
            /* Seed quote context from the byte the entity actually rendered
             * (e.g. `&amp;` -> '&' is right-context; `&#32;` -> ' ' is left),
             * not a blanket 0 which would force an opening quote. */
            if (UNEXPECTED(r->render_opts & MDPARSER_RF_SMART)) {
                if (cp != UINT_MAX) {
                    r->prev_char = mdm_codepoint_quote_char(cp);
                } else if (r->cur->s && ZSTR_LEN(r->cur->s) > 0) {
                    r->prev_char = mdm_trailing_quote_char(ZSTR_VAL(r->cur->s), ZSTR_LEN(r->cur->s));
                }
            }
            break;
        }
        case MD_TEXT_CODE:
        case MD_TEXT_LATEXMATH:
            /* Verbatim TeX / code: HTML-escape, never SmartyPants. */
            mdm_escape_html(r, text, size);
            if (UNEXPECTED((r->render_opts & MDPARSER_RF_SMART) && size)) {
                r->prev_char = mdm_trailing_quote_char(text, size);
            }
            break;
        default:  /* MD_TEXT_NORMAL */
            if (UNEXPECTED(r->render_opts & MDPARSER_RF_SMART)) {
                render_smart(r, text, size);
            } else {
                mdm_escape_html(r, text, size);
            }
            break;
    }
    return mdparser_md4c_cb_status(0);
}

/* ===================================================================
 * Entry point
 * =================================================================== */

zend_string *mdparser_md4c_render_html(const char *src, size_t len,
    unsigned parser_flags, int render_opts, int *status)
{
    mdm_ctx r;
    memset(&r, 0, sizeof(r));
    r.render_opts = render_opts;
    r.wikilinks_enabled = (parser_flags & MD_FLAG_WIKILINKS) != 0;
    r.cur = &r.main;
    r.prev_char = 0;

    if (render_opts & MDPARSER_RF_HEADING_ANCHORS)
        mdm_slugs_init(&r.slugs);

    bool owned = false;
    size_t use_len = len;
    const char *use_src = src;
    mdparser_md4c_skip_bom(&use_src, &use_len);
    if (render_opts & MDPARSER_RF_VALIDATE_UTF8) {
        use_src = mdparser_md4c_validate_utf8(use_src, use_len, &use_len, &owned);
        if (!use_src) {
            mdm_slugs_destroy(&r.slugs);
            *status = MDM_ERR_MEMORY;
            return NULL;
        }
    }

    /* Reserve up to 1 MiB. HTML markup typically expands past raw input, so
     * seed ~1.25× (still capped) to cut early reallocs on ordinary docs
     * without making sparse large inputs pay for output they never produce. */
    if (use_len) {
        size_t reserve;
        if (use_len >= MDPARSER_INITIAL_OUTPUT_RESERVE_MAX) {
            reserve = MDPARSER_INITIAL_OUTPUT_RESERVE_MAX;
        } else {
            size_t extra = use_len / 4;
            reserve = (use_len + extra <= MDPARSER_INITIAL_OUTPUT_RESERVE_MAX)
                ? use_len + extra : MDPARSER_INITIAL_OUTPUT_RESERVE_MAX;
        }
        smart_str_alloc(&r.main, reserve, 0);
    }

    r.src_begin = use_src;
    r.src_end = use_src + use_len;

    MD_PARSER parser = {
        0,
        parser_flags,
        render_enter_block,
        render_leave_block,
        render_enter_span,
        render_leave_span,
        render_text,
        NULL,
        NULL
    };

    bool bailed_out;
    bool limit_exceeded;
    bool alloc_failed;
    int rc = mdparser_md4c_parse(use_src, (MD_SIZE)use_len, &parser, &r,
        &bailed_out, &limit_exceeded, &alloc_failed);

    if (owned) efree((void *)use_src);
    smart_str_free(&r.heading_html);
    smart_str_free(&r.heading_text);
    smart_str_free(&r.slug_buf);
    mdm_slugs_destroy(&r.slugs);

    if (UNEXPECTED(bailed_out)) {
        smart_str_free(&r.main);
        zend_bailout();
    }

    if (UNEXPECTED(rc != 0)) {
        smart_str_free(&r.main);
        *status = (limit_exceeded || alloc_failed) ? MDM_ERR_MEMORY : MDM_ERR_PARSE;
        return NULL;
    }

    *status = MDM_OK;
    /* Trims the reserve/page-rounding slack: the returned string can outlive
     * the call by a long time (render caches), so it should not pin it. */
    return smart_str_extract(&r.main);  /* ownership transfers to caller */
}
