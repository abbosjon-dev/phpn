# gdb pretty-printers for phpn programs (phpn debug / phpn dap).
#
#   (gdb) source /path/to/phpn/tools/gdb/phpn.py
#   (gdb) p v_name          -> "world"
#   (gdb) p v_list          -> array(4) = {[0] = 1, [1] = 2, [2] = 3, ["k"] = "v"}
#   (gdb) phpn-bt           -> PHP call stack from phpn_frames
#
# A phpn Value is a tagged union (runtime/phpn.h): t = type tag, len = string length, then a payload union.
import re

import gdb

T_NULL, T_BOOL, T_INT, T_FLOAT, T_STRING, T_ARRAY, T_CLOSURE, T_OBJECT, T_RESOURCE, T_UNDEF, T_REF = range(11)
MAX_STR = 200
MAX_CHILDREN = 200


def _cstr(ptr, limit=256):
    try:
        if int(ptr) == 0:
            return ''
        return ptr.string()
    except gdb.error:
        return '?'


def _php_string(v, limit=MAX_STR):
    n = int(v['len'])
    try:
        data = v['s']['data']
        raw = gdb.selected_inferior().read_memory(data.address if data.type.code == gdb.TYPE_CODE_ARRAY else data, min(n, limit))
        s = bytes(raw).decode('utf-8', 'replace')
    except (gdb.error, gdb.MemoryError):
        return '<unreadable string>'
    s = s.replace('\\', '\\\\').replace('"', '\\"').replace('\n', '\\n').replace('\t', '\\t')
    return '"' + s + ('..." (%d bytes)' % n if n > limit else '"')


def class_name(cls_ptr):
    try:
        return _cstr(cls_ptr.dereference()['name'])
    except gdb.error:
        return '?'


def value_summary(v):
    """One-line PHP-style rendering of a Value (gdb.Value of type Value)."""
    t = int(v['t'])
    if t == T_NULL or t == T_UNDEF:
        return 'null' if t == T_NULL else 'uninitialized'
    if t == T_BOOL:
        return 'true' if int(v['i']) else 'false'
    if t == T_INT:
        return str(int(v['i']))
    if t == T_FLOAT:
        f = float(v['f'])
        s = repr(f)
        return s[:-2] if s.endswith('.0') and abs(f) < 1e15 else s
    if t == T_STRING:
        return _php_string(v)
    if t == T_ARRAY:
        a = v['a']
        return 'array(%d)' % int(a['count']) if int(a) else 'array(?)'
    if t == T_OBJECT:
        o = v['o']
        if not int(o):
            return 'object(?)'
        return '%s#%d' % (class_name(o['cls']), int(o['id']))
    if t == T_CLOSURE:
        c = v['c']
        return 'Closure(%s)' % (_cstr(c['name']) if int(c) else '?')
    if t == T_RESOURCE:
        r = v['r']
        return 'resource(%d)' % (int(r['id']) if int(r) else 0)
    if t == T_REF:
        return '&' + value_summary(v['p'].dereference())
    return '<uninitialized>'


def _key(k):
    t = int(k['t'])
    if t == T_INT:
        return '[%d]' % int(k['i'])
    if t == T_STRING:
        return '[%s]' % _php_string(k, 80)
    return '[%s]' % value_summary(k)


def value_children(v):
    """(name, gdb.Value) pairs: array elements, object properties."""
    t = int(v['t'])
    out = []
    if t == T_REF:
        return value_children(v['p'].dereference())
    if t == T_ARRAY and int(v['a']):
        a = v['a']
        used = int(a['used'])
        e = a['e']
        for i in range(min(used, 100000)):
            ent = e[i]
            if int(ent['key']['t']) == T_UNDEF:
                continue
            out.append((_key(ent['key']), ent['val']))
            if len(out) >= MAX_CHILDREN:
                break
    elif t == T_OBJECT and int(v['o']):
        o = v['o']
        cls = o['cls'].dereference()
        n = int(cls['n_props'])
        props = cls['props']
        vis = {1: '', 2: ':protected', 4: ':private'}
        for i in range(n):
            p = props[i]
            out.append(('[%s%s]' % (_cstr(p['name']), vis.get(int(p['vis']), '')), o['props'][i]))
        dyn = o['dyn']
        if int(dyn):
            for i in range(int(dyn['used'])):
                ent = dyn['e'][i]
                if int(ent['key']['t']) != T_UNDEF:
                    out.append((_key(ent['key']), ent['val']))
    elif t == T_CLOSURE and int(v['c']):
        c = v['c']
        for i in range(int(c['n'])):
            out.append(('[use %d]' % i, c['cap'][i]))
    return out


class ValuePrinter:
    def __init__(self, val):
        self.val = val

    def to_string(self):
        try:
            return value_summary(self.val)
        except gdb.error as e:
            return '<error: %s>' % e

    def children(self):
        try:
            return iter(value_children(self.val))
        except gdb.error:
            return iter([])

    def num_children(self):
        try:
            t = int(self.val['t'])
            if t == T_ARRAY and int(self.val['a']):
                return min(int(self.val['a']['count']), MAX_CHILDREN)
            if t == T_OBJECT and int(self.val['o']):
                return len(value_children(self.val))
            if t == T_CLOSURE and int(self.val['c']):
                return int(self.val['c']['n'])
        except gdb.error:
            pass
        return 0


class ValuePtrPrinter:
    """Value * (a boxed variable: used by reference, or a global/static captured by reference)."""

    def __init__(self, val):
        self.val = val

    def to_string(self):
        if not int(self.val):
            return 'NULL'
        return value_summary(self.val.dereference())

    def children(self):
        if not int(self.val):
            return iter([])
        return iter(value_children(self.val.dereference()))


def lookup(val):
    t = val.type.strip_typedefs()
    if t.code == gdb.TYPE_CODE_STRUCT and t.tag == 'Value':
        return ValuePrinter(val)
    if t.code == gdb.TYPE_CODE_PTR:
        target = t.target().strip_typedefs()
        if target.code == gdb.TYPE_CODE_STRUCT and target.tag == 'Value':
            return ValuePtrPrinter(val)
    return None


def php_stack():
    """[(function, file, line)] from phpn_frames: innermost first."""
    depth = int(gdb.parse_and_eval('phpn_depth'))
    cur = int(gdb.parse_and_eval('phpn_line'))
    files = gdb.parse_and_eval('phpn_files')
    frames = gdb.parse_and_eval('phpn_frames')
    out = []

    def where(packed):
        try:
            return _cstr(files[packed >> 24]), packed & 0xFFFFFF
        except gdb.error:
            return '?', packed & 0xFFFFFF

    line = cur
    for d in range(depth - 1, -1, -1):
        fi = frames[d]['fi']
        name = _cstr(fi['fn'])
        if int(fi['cls']):
            name = _cstr(fi['cls']) + _cstr(fi['type']) + name
        f, ln = where(line)
        out.append((name, f, ln))
        line = int(frames[d]['line'])
    f, ln = where(line)
    out.append(('{main}', f, ln))
    return out


def _demangle_parts(s):
    """CodeGen::mangle() reversed: `__` -> `_`, `_xHH` -> byte; a single `_` separates parts."""
    parts = ['']
    i = 0
    while i < len(s):
        ch = s[i]
        if ch != '_':
            parts[-1] += ch
        elif s[i + 1:i + 2] == '_':
            parts[-1] += '_'
            i += 1
        elif s[i + 1:i + 2] == 'x' and re.match(r'[0-9a-f]{2}$', s[i + 2:i + 4]):
            parts[-1] += chr(int(s[i + 2:i + 4], 16))
            i += 3
        else:
            parts.append('')
        i += 1
    return parts


def php_name(cfn):
    """C function name -> PHP name (phpn_main -> {main}, m_Point_len -> Point->len, f_add -> add)."""
    if cfn == 'phpn_main':
        return '{main}'
    m = re.match(r'(f|fw|m|gb)_(.+)$', cfn or '')
    if m:
        parts = _demangle_parts(m.group(2))
        if m.group(1) == 'm' and len(parts) >= 2:
            return parts[0] + '->' + parts[1]
        return '::'.join(parts) + (' (generator)' if m.group(1) == 'gb' else '')
    if cfn and re.search(r'closure|^cf_|^cl_', cfn):
        return '{closure}'
    return cfn or '??'


def php_stack_debug():
    """[(function, file, line)] from gdb's frames that map to PHP source (phpn debug builds): innermost first."""
    out = []
    f = gdb.newest_frame()
    while f is not None:
        if _php_frame(f):
            sal = f.find_sal()
            out.append((php_name(f.name()), sal.symtab.filename, sal.line))
        f = f.older()
    return out


class PhpnBacktrace(gdb.Command):
    """phpn-bt: the PHP call stack: from the debug info in a `phpn debug` build, otherwise from phpn_frames."""

    def __init__(self):
        super().__init__('phpn-bt', gdb.COMMAND_STACK)

    def invoke(self, arg, from_tty):
        stack = php_stack_debug() or php_stack()
        for i, (name, f, ln) in enumerate(stack):
            print('#%-3d %s() at %s:%d' % (i, name, f, ln))


def register(objfile=None):
    target = objfile.pretty_printers if objfile is not None else gdb.pretty_printers
    if lookup not in target:
        target.append(lookup)


register()
try:
    PhpnBacktrace()
except RuntimeError:
    pass


def _php_frame(frame):
    try:
        sal = frame.find_sal()
        return sal.symtab is not None and sal.symtab.filename.endswith(('.php', '.tpl'))
    except gdb.error:
        return False


class PhpnStep(gdb.Command):
    """phpn-step: step into the PHP function called on this line (also through method dispatch in the runtime),
    or to the next line if none is called. Plain `step` cannot enter methods: the runtime has no line info."""

    def __init__(self):
        super().__init__('phpn-step', gdb.COMMAND_RUNNING)

    def invoke(self, arg, from_tty):
        bp = gdb.Breakpoint('phpn_frame_push', internal=True, temporary=True)
        bp.silent = True
        gdb.execute('next', to_string=not from_tty)
        if bp.is_valid():
            bp.delete()
        elif gdb.selected_frame().name() == 'phpn_frame_push':
            gdb.execute('finish', to_string=True)
            gdb.execute('frame', to_string=False)


class PhpnFinish(gdb.Command):
    """phpn-finish: run until the current PHP function returns to its PHP caller."""

    def __init__(self):
        super().__init__('phpn-finish', gdb.COMMAND_RUNNING)

    def invoke(self, arg, from_tty):
        gdb.execute('finish', to_string=True)
        for _ in range(20):
            f = gdb.selected_frame()
            if _php_frame(f) or f.name() in (None, 'main'):
                break
            gdb.execute('finish', to_string=True)
        gdb.execute('frame')


try:
    PhpnStep()
    PhpnFinish()
except RuntimeError:
    pass
