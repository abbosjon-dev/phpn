/* mbstring: the GB18030 and GB18030-2022 tables (runtime/mbext.h), linked into a program only when its source names
 * one of them (module mbstring_gb18030 in src/Driver.php). */
#include <stddef.h>
#include "mbext.h"
#include "mbdata_gb18030.h"

static const MbGb mb_gb_tables = {
    gb_lin, gb_ofs, MBEXT_N(gb_ofs), {gb_uni, gb22_uni}, {gb_ofs, gb22_ofs}, {MBEXT_N(gb_uni) / 2, MBEXT_N(gb22_uni) / 2},
    {gb_dec2, gb22_dec2}, {MBEXT_NP(gb_dec2), MBEXT_NP(gb22_dec2)}, {gb_dec4, gb22_dec4}, {MBEXT_NP(gb_dec4), MBEXT_NP(gb22_dec4)},
    {gb_enc, gb22_enc}, {MBEXT_NP(gb_enc), MBEXT_NP(gb22_enc)},
};

const MbGb *phpn_mb_gb(void) { return &mb_gb_tables; }
