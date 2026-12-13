/* mbstring: the large tables of the rarer encodings (runtime/mbext.h), linked into a program only when its source
 * names one of these encodings (module mbstring_ext in src/Driver.php). */
#include <stddef.h>
#include "mbext.h"
#include "mbdata_ext.h"

static const MbExt mb_ext_tables = {mb_mobile, (int)(sizeof mb_mobile / sizeof mb_mobile[0])};

const MbExt *phpn_mb_ext(void) { return &mb_ext_tables; }
