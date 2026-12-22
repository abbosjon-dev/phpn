/* mbstring: the JIS X 0213 tables of EUC-JP-2004, SJIS-2004 and ISO-2022-JP-2004 (runtime/mbext.h), linked into a
 * program only when its source names one of them (module mbstring_jis2004 in src/Driver.php). */
#include <stddef.h>
#include "mbext.h"
#include "mbdata_jis2004.h"

static const MbJx mb_jx_tables = {
    jx_ucs, MBEXT_N(jx_ucs), jx_u5_key, jx_u5_cp, MBEXT_N(jx_u5_key),
    jx_u2_key, jx_u2_key_b, jx_u2_tbl, jx_u2_fb, MBEXT_N(jx_u2_key), jx_p2row, MBEXT_N(jx_p2row), jx_enc, MBEXT_NP(jx_enc),
};

const MbJx *phpn_mb_jx(void) { return &mb_jx_tables; }
