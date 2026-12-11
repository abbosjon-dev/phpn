// phpn (web), an emscripten JavaScript library (--js-library): the JavaScript engine's stack.
//
// Wasm frames live on the engine's own stack (~1 MB in browsers and node), which a deep recursion uses up before
// the C stack. A deep PHP call asks first whether it has room (runtime/gen.c phpn_js_stack_check(): 512 KB, or
// near the end of the stack 128 KB, for the next calls and for making the Error) and throws PHP's stack overflow
// Error when it has not. The question is Module.phpnStackRoom: a call pushes its arguments on the stack, so an
// engine without that much room for them throws (V8, JavaScriptCore: RangeError; SpiderMonkey: InternalError)
// before calling. It is tried once at startup, at the bottom of the stack: an engine where even that fails gets
// no check.
// PHPN_WEB_STACK_PROBE=0 (node) or Module.phpnNoStackProbe turn it off (tests of what happens without it).
//
// The engine's RangeError can still come (deep recursion in a builtin, or with the check off). Wasm code cannot
// catch it: it unwinds every wasm frame up to the JavaScript that called into wasm, here.
//  - In a generator or Fiber: with JSPI its call ends (runtime/gen.c phpn_jspi_resume); with ASYNCIFY the fiber
//    trampoline gets it (below). The generator or fiber is over, and the side that resumed it goes on: it gets the
//    stack overflow Error.
//  - On the main stack: the program ends as with an uncaught Error (exit status 255), not with the RangeError.
addToLibrary({
#if ASYNCIFY == 1
  $phpnStackRecover__deps: ['$Fibers', '$Asyncify', '$runtimeKeepalivePush', 'phpn_web_stack_overflow', 'phpn_web_stack_fatal'],
#else
  $phpnStackRecover__deps: ['phpn_web_stack_fatal'],
#endif
  $phpnStackRecover__postset: `
    // phpnStackRoom(big): room for 512 KB (big) or 128 KB more
    Module['phpnStackRoom'] = (function () {
      try {
        if (Module['phpnNoStackProbe'] || (typeof process === 'object' && process.env && process.env['PHPN_WEB_STACK_PROBE'] === '0')) return null;
        var small = new Array(16384).fill(0), big = new Array(65536).fill(0), f = function () {};
        f.apply(null, small);
        try {
          f.apply(null, big);
        } catch (e) {
          big = null;
        }
        // how much room a stack has at its bottom (at least): PHP calls of a stack that starts there are not checked
        // until they could have used it up (with ASYNCIFY a fiber or generator always runs alone on the stack)
        Module['phpnStackBottom'] = 128 * 1024;
        for (var kb of [768, 512, 256]) {
          try {
            f.apply(null, new Array(kb * 128));
            Module['phpnStackBottom'] = kb * 1024;
            break;
          } catch (e) {}
        }
        // a bound function pushes its bound arguments faster than apply copies an array
        // (apply where an engine does not bind that many)
        var bound = (args) => {
          try {
            return f.bind.apply(f, [null].concat(args));
          } catch (e) {
            return () => f.apply(null, args);
          }
        };
        small = bound(small);
        if (big) big = bound(big);
        return function (b) {
          if (b && !big) return 0;
          try {
            // (an engine without the room throws before it copies anything: a failed question is cheap)
            (b ? big : small)();
            return 1;
          } catch (e) {
            return 0;
          }
        };
      } catch (e) {
        return null;
      }
    })();
    // the engine's stack overflow (RangeError: Maximum call stack size exceeded; InternalError: too much recursion)
    Module['phpnStackOverflow'] = (e) => !!e && typeof e === 'object' && /call stack|too much recursion|stack overflow/i.test(String(e.message));
#if ASYNCIFY == 1
    var phpnFinishContextSwitch = Fibers.finishContextSwitch;
    Fibers.finishContextSwitch = (fiber) => {
      try {
        phpnFinishContextSwitch(fiber);
      } catch (e) {
        if (!phpnStackRecover(e)) throw e;
      }
    };
#endif
  `,
  // true: handled (with ASYNCIFY the fiber trampoline goes on with the fiber that resumed the one that overflowed)
  $phpnStackRecover: (e) => {
    if (ABORT || !Module['phpnStackOverflow'](e)) return false;
#if ASYNCIFY == 1
    // it can have run out while a fiber was rewound
    if (Asyncify.state === Asyncify.State.Rewinding) _asyncify_stop_rewind();
    Asyncify.state = Asyncify.State.Normal;
    Asyncify.currData = null;
    var resumer = _phpn_web_stack_overflow();
    if (resumer) {
      // the rewinding of the resumer lets go of the runtime once more than a normal switch back would have
      runtimeKeepalivePush();
      Fibers.nextFiber = resumer;
      return true;
    }
#endif
    _phpn_web_stack_fatal(); // exits
    return true;
  },

  // emscripten's handleException (callMain and the callbacks into wasm, the rewinding of a fiber among them), with
  // the stack overflow handled first
  $handleException__deps: ['$phpnStackRecover'],
  $handleException: (e) => {
    if (!(e instanceof ExitStatus || e == 'unwind')) {
      try {
        if (phpnStackRecover(e)) return EXITSTATUS;
      } catch (x) {
        e = x;
      }
    }
    if (e instanceof ExitStatus || e == 'unwind') return EXITSTATUS;
    quit_(1, e);
  },
});
