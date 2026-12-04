/* phpn iOS app host: the real main() of an app exported with `phpn ios`.
 *
 * STATUS: experimental — written without access to a Mac; not yet run on a device or simulator.
 *
 * The generated program is compiled with -DPHPN_LIB, so its entry point is phpn_app_main() instead of main()
 * (the same trick as the Android .so). main() starts UIKit (UIApplicationMain); the PHP program runs on its own
 * thread (16 MB stack) because its event loop blocks in ui_plat_poll() (ui_ios.m).
 *   - working directory: the app's Documents folder (so app.db and other files persist between launches);
 *   - fonts: DejaVuSans*.ttf from the app bundle (PHPN_UI_FONT / PHPN_UI_FONT_BOLD for ui_soft.c);
 *   - CA certificates for mbedTLS: cacert.pem from the app bundle (PHPN_CA_FILE), if the exporter added one;
 *   - UI program (-DPHPN_IOS_UI): the root view controller comes from ui_ios.m; when the program ends the app exits;
 *   - console program: stdout/stderr are shown in a read-only text view (and still go to the Xcode console).
 * Written for ARC. */
#import <UIKit/UIKit.h>

#include <pthread.h>
#include <setjmp.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

extern int phpn_app_main(int argc, char **argv);
extern jmp_buf *phpn_exit_jmp;
extern int phpn_exit_code;
#ifdef PHPN_IOS_UI
UIViewController *phpn_ios_ui_controller(void);
#endif

static char *app_argv0 = "phpn-app";

/* ---------- console program: output on screen ---------- */

@interface PhpnConsoleController : UIViewController
@property (nonatomic, strong) UITextView *text;
@property (nonatomic, strong) NSMutableData *output;
- (void)append:(NSData *)d;
@end

static PhpnConsoleController *g_console = nil;

@implementation PhpnConsoleController
- (instancetype)init {
    if ((self = [super initWithNibName:nil bundle:nil])) self.output = [NSMutableData data];
    return self;
}

- (void)viewDidLoad {
    [super viewDidLoad];
    self.view.backgroundColor = UIColor.systemBackgroundColor;
    self.text = [[UITextView alloc] initWithFrame:CGRectZero];
    self.text.editable = NO;
    self.text.font = [UIFont monospacedSystemFontOfSize:13 weight:UIFontWeightRegular];
    self.text.translatesAutoresizingMaskIntoConstraints = NO;
    [self.view addSubview:self.text];
    UILayoutGuide *g = self.view.safeAreaLayoutGuide;
    [NSLayoutConstraint activateConstraints:@[
        [self.text.topAnchor constraintEqualToAnchor:g.topAnchor],
        [self.text.bottomAnchor constraintEqualToAnchor:g.bottomAnchor],
        [self.text.leadingAnchor constraintEqualToAnchor:g.leadingAnchor constant:8],
        [self.text.trailingAnchor constraintEqualToAnchor:g.trailingAnchor constant:-8],
    ]];
    [self append:nil];
}

- (void)append:(NSData *)d {
    if (d) [self.output appendData:d];
    if (!self.isViewLoaded) return; /* shown in viewDidLoad */
    /* decode everything so far: a chunk may end in the middle of a UTF-8 sequence (then wait for the rest) */
    NSString *s = [[NSString alloc] initWithData:self.output encoding:NSUTF8StringEncoding];
    if (!s) return;
    self.text.text = s;
    if (s.length) [self.text scrollRangeToVisible:NSMakeRange(s.length - 1, 1)];
}
@end

static int saved_stderr = -1;

static void *output_thread(void *arg) {
    int fd = (int)(intptr_t)arg;
    char buf[4096];
    ssize_t r;
    while ((r = read(fd, buf, sizeof buf)) > 0) {
        if (saved_stderr >= 0) (void)!write(saved_stderr, buf, (size_t)r); /* Xcode console too */
        NSData *d = [NSData dataWithBytes:buf length:(NSUInteger)r];
        dispatch_async(dispatch_get_main_queue(), ^{ [g_console append:d]; });
    }
    return NULL;
}

static void redirect_stdio(void) {
    int p[2];
    if (pipe(p) != 0) return;
    saved_stderr = dup(2);
    setvbuf(stderr, NULL, _IONBF, 0);
    dup2(p[1], 1);
    dup2(p[1], 2);
    close(p[1]);
    pthread_t t;
    pthread_create(&t, NULL, output_thread, (void *)(intptr_t)p[0]);
    pthread_detach(t);
}

/* ---------- the PHP program thread ---------- */

static void *app_thread(void *arg) {
    (void)arg;
    jmp_buf jb;
    phpn_exit_jmp = &jb;
    if (setjmp(jb) == 0) {
        char *argv[] = {app_argv0, NULL};
        phpn_app_main(1, argv);
    }
    phpn_exit_jmp = NULL;
    fflush(stdout);
    fflush(stderr);
    int code = phpn_exit_code;
#ifdef PHPN_IOS_UI
    /* the UI loop has ended (e.g. the root page's back action): nothing is left to show */
    dispatch_async(dispatch_get_main_queue(), ^{ exit(code); });
#else
    fprintf(stderr, "\n[program finished, exit code %d]\n", code);
#endif
    return NULL;
}

static void setup_environment(void) {
    NSArray<NSString *> *docs = NSSearchPathForDirectoriesInDomains(NSDocumentDirectory, NSUserDomainMask, YES);
    if (docs.count) {
        [NSFileManager.defaultManager createDirectoryAtPath:docs[0] withIntermediateDirectories:YES attributes:nil error:nil];
        if (chdir(docs[0].fileSystemRepresentation) != 0) perror("chdir(Documents)");
    }
    setenv("TMPDIR", NSTemporaryDirectory().fileSystemRepresentation, 0);
    NSString *regular = [NSBundle.mainBundle pathForResource:@"DejaVuSans" ofType:@"ttf"];
    NSString *bold = [NSBundle.mainBundle pathForResource:@"DejaVuSans-Bold" ofType:@"ttf"];
    if (regular) setenv("PHPN_UI_FONT", regular.fileSystemRepresentation, 0);
    if (bold) setenv("PHPN_UI_FONT_BOLD", bold.fileSystemRepresentation, 0);
    /* https:// via mbedTLS: iOS has no CA bundle file, the exporter ships one (when the program uses http()) */
    NSString *cas = [NSBundle.mainBundle pathForResource:@"cacert" ofType:@"pem"];
    if (cas) setenv("PHPN_CA_FILE", cas.fileSystemRepresentation, 0);
}

static void start_app_thread(void) {
    pthread_attr_t attr;
    pthread_attr_init(&attr);
    pthread_attr_setstacksize(&attr, 16 << 20); /* 16 MB for deep recursion */
    pthread_attr_setdetachstate(&attr, PTHREAD_CREATE_DETACHED);
    pthread_t t;
    if (pthread_create(&t, &attr, app_thread, NULL) != 0) fprintf(stderr, "phpn: cannot start the program thread\n");
    pthread_attr_destroy(&attr);
}

/* ---------- UIKit lifecycle ---------- */

@interface PhpnAppDelegate : UIResponder <UIApplicationDelegate>
@end

@implementation PhpnAppDelegate
- (BOOL)application:(UIApplication *)app didFinishLaunchingWithOptions:(NSDictionary *)options {
    (void)app; (void)options;
    setup_environment();
#ifndef PHPN_IOS_UI
    g_console = [[PhpnConsoleController alloc] init]; /* collects output until its view is shown */
    redirect_stdio();
#endif
    start_app_thread(); /* a UI program waits in ui_plat_open() until the view is laid out */
    return YES;
}

- (UISceneConfiguration *)application:(UIApplication *)app
    configurationForConnectingSceneSession:(UISceneSession *)session
                                   options:(UISceneConnectionOptions *)options {
    (void)app; (void)options;
    UISceneConfiguration *c = [[UISceneConfiguration alloc] initWithName:@"Default" sessionRole:session.role];
    c.delegateClass = NSClassFromString(@"PhpnSceneDelegate");
    return c;
}
@end

@interface PhpnSceneDelegate : UIResponder <UIWindowSceneDelegate>
@property (nonatomic, strong) UIWindow *window;
@end

@implementation PhpnSceneDelegate
- (void)scene:(UIScene *)scene willConnectToSession:(UISceneSession *)session options:(UISceneConnectionOptions *)options {
    (void)session; (void)options;
    if (![scene isKindOfClass:[UIWindowScene class]]) return;
    self.window = [[UIWindow alloc] initWithWindowScene:(UIWindowScene *)scene];
#ifdef PHPN_IOS_UI
    self.window.rootViewController = phpn_ios_ui_controller();
#else
    self.window.rootViewController = g_console;
#endif
    [self.window makeKeyAndVisible];
}
@end

int main(int argc, char *argv[]) {
    if (argc > 0 && argv[0]) app_argv0 = argv[0];
    @autoreleasepool {
        return UIApplicationMain(argc, argv, nil, NSStringFromClass([PhpnAppDelegate class]));
    }
}
