/* mbstring: EUC-TW's CNS 11643 tables (runtime/mbext.h), linked into a program only when its source names EUC-TW
 * (module mbstring_cns in src/Driver.php). */
#include <stddef.h>
#include "mbext.h"
#include "mbdata_cns.h"

static const MbCns mb_cns_tables = {
    {cns_p1, cns_p2, cns_p14}, {MBEXT_N(cns_p1), MBEXT_N(cns_p2), MBEXT_N(cns_p14)}, cns_enc, MBEXT_NP(cns_enc),
};

const MbCns *phpn_mb_cns(void) { return &mb_cns_tables; }
