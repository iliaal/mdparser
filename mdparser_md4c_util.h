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

#ifndef MDPARSER_MD4C_UTIL_H
#define MDPARSER_MD4C_UTIL_H

#include "php.h"
#include "zend_smart_str.h"
#include "md4c.h"

/* Speculative output capacity helps ordinary documents but must not scale to
 * the full size of sparse input whose rendered form is tiny. */
#define MDPARSER_INITIAL_OUTPUT_RESERVE_MAX ((size_t)(1024UL * 1024UL))

/* Expected length (1..4) of the UTF-8 sequence starting at p, 0 if invalid.
 * Validates continuation bytes, overlong forms, surrogates, and the
 * U+10FFFF ceiling (RFC 3629). */
size_t mdparser_md4c_utf8_seqlen(const unsigned char *p, size_t avail);

/* A decoded scalar must not be NUL, a surrogate, or above U+10FFFF. */
static zend_always_inline bool mdparser_md4c_valid_cp(unsigned cp)
{
    return cp != 0 && cp <= 0x10ffff && (cp < 0xd800 || cp > 0xdfff);
}

/* Encode a decoded scalar into a caller-owned buffer of at least four bytes.
 * Invalid scalars become U+FFFD. Each renderer applies its own escaping. */
static zend_always_inline size_t mdparser_md4c_encode_cp(char *out, unsigned cp)
{
    if (UNEXPECTED(!mdparser_md4c_valid_cp(cp))) {
        cp = 0xfffd;
    }
    if (cp <= 0x7f) {
        out[0] = (char)cp;
        return 1;
    }
    if (cp <= 0x7ff) {
        out[0] = (char)(0xc0 | (cp >> 6));
        out[1] = (char)(0x80 | (cp & 0x3f));
        return 2;
    }
    if (cp <= 0xffff) {
        out[0] = (char)(0xe0 | (cp >> 12));
        out[1] = (char)(0x80 | ((cp >> 6) & 0x3f));
        out[2] = (char)(0x80 | (cp & 0x3f));
        return 3;
    }
    out[0] = (char)(0xf0 | (cp >> 18));
    out[1] = (char)(0x80 | ((cp >> 12) & 0x3f));
    out[2] = (char)(0x80 | ((cp >> 6) & 0x3f));
    out[3] = (char)(0x80 | (cp & 0x3f));
    return 4;
}

/* Append codepoint `cp` to `out` as UTF-8, substituting U+FFFD for NUL,
 * surrogates, and out-of-range values. Shared by the raw entity decoder. */
void mdparser_md4c_append_cp(smart_str *out, unsigned cp);

/* Append text with each NUL byte replaced by U+FFFD. */
void mdparser_md4c_append_nul_replaced(smart_str *out, const char *text, size_t size);

/* Decode one MD_TEXT_ENTITY token (e.g. "&amp;", "&#65;", "&#x41;") into
 * raw UTF-8 bytes appended to `out`. Unknown entities pass through as their
 * original text. Callers still escape or filter the decoded bytes for their
 * own output context. */
void mdparser_md4c_decode_entity(smart_str *out, const char *text, MD_SIZE size);

/* Entity dispatch shared by every decoder. Stores up to two codepoints in
 * `cps` and returns how many (1 or 2), or 0 for unknown entities, whose raw
 * text the caller passes through. Each sink applies its own output policy:
 * raw sinks use mdparser_md4c_append_cp, the HTML sink re-escapes. */
int mdparser_md4c_decode_entity_cps(const char *text, MD_SIZE size, unsigned cps[2]);

/* validateUtf8 pre-pass shared by every md4c render path (HTML/XML/AST).
 * md4c never validates UTF-8; this restores the U+FFFD substitution for
 * invalid sequences. If `src` is already clean, returns `src` and sets
 * *owned=false. Otherwise returns an emalloc'd sanitized copy (invalid bytes
 * -> U+FFFD), sets *owned=true, and writes the new length to *out_len. The
 * caller must efree the result iff *owned is true. Returns NULL with
 * *owned=false when the copy would cross memory_limit on engines that queue
 * the memory-limit error (ZEND_HAS_OOM); the error is then pending. */
const char *mdparser_md4c_validate_utf8(const char *src, size_t len,
    size_t *out_len, bool *owned);

/* Entity-decoded attribute bytes. Plain attributes borrow md4c's storage;
 * attributes containing entities or NULs use `storage`. Always destroy the
 * view after consuming `text`, whether or not the fast path allocated. */
typedef struct {
    const char *text;
    size_t size;
    smart_str storage;
} mdparser_md4c_attr_view;

void mdparser_md4c_attr_view_init_slow(mdparser_md4c_attr_view *view,
    const MD_ATTRIBUTE *attr);

static zend_always_inline void mdparser_md4c_attr_view_init(
    mdparser_md4c_attr_view *view, const MD_ATTRIBUTE *attr)
{
    view->storage.s = NULL;
    view->storage.a = 0;

    if (UNEXPECTED(attr == NULL || attr->text == NULL || attr->size == 0)) {
        view->text = "";
        view->size = 0;
        return;
    }
    /* A single substring spans the whole value when substr_offsets[1]
     * already reaches attr->size. Entity / NUL substrings still need real
     * decoding; a plain substring decodes to itself. */
    if (EXPECTED(attr->substr_offsets[1] >= attr->size &&
        attr->substr_types[0] != MD_TEXT_ENTITY &&
        attr->substr_types[0] != MD_TEXT_NULLCHAR)) {
        view->text = attr->text;
        view->size = attr->size;
        return;
    }

    mdparser_md4c_attr_view_init_slow(view, attr);
}

static zend_always_inline void mdparser_md4c_attr_view_destroy(
    mdparser_md4c_attr_view *view)
{
    if (UNEXPECTED(view->storage.s != NULL)) {
        smart_str_free(&view->storage);
    }
}

/* Skip a single leading UTF-8 BOM (EF BB BF) in place. md4c doesn't strip
 * it, so it would leak into output and hide line-leading syntax on the first
 * line (ATX headings, list markers, blockquotes). Mirrors md4c-html's
 * MD_HTML_FLAG_SKIP_UTF8_BOM. */
static inline void mdparser_md4c_skip_bom(const char **src, size_t *len)
{
    const unsigned char *p = (const unsigned char *)*src;
    if (*len >= 3 && p[0] == 0xEF && p[1] == 0xBB && p[2] == 0xBF) {
        *src += 3;
        *len -= 3;
    }
}

#endif
