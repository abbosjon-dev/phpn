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
 *   - console program: stdout/stderr are shown in a read-only text view (and still go to the Xcode console);
 *   - push notifications (-DPHPN_PUSH, the program uses push_subscribe()): APNs registration, the device token and
 *     received / tapped notifications for runtime/mod_push.c (UNTESTED on a device: compiled in CI only).
 * Written for ARC. */
#import <UIKit/UIKit.h>
#ifdef PHPN_PUSH
#import <UserNotifications/UserNotifications.h>
#endif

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

/* ---------- remote push notifications (APNs) for runtime/mod_push.c ----------
 * push_subscribe() asks for permission and calls registerForRemoteNotifications; the device token (hex) arrives in
 * the app delegate. Events for the program: 't' token, 'm' a notification arrived while the app is in front (not
 * shown by the system then) or a silent one (content-available), 'o' the user tapped a notification, 'e' an error.
 * The data of 'm' / 'o' is JSON: {"title", "body", "data": {the payload's other keys}}. */
#ifdef PHPN_PUSH
char *phpn_ios_push_subscribe(void);
char *phpn_ios_push_token(void);
char *phpn_ios_push_poll(int *type);

static NSMutableArray<NSArray *> *push_queue;
static NSString *push_device_token;
static NSObject *push_lock;

static void push_enqueue(NSString *type, NSString *data) {
    @synchronized (push_lock) {
        if (!push_queue) push_queue = [NSMutableArray array];
        if (push_queue.count >= 100) [push_queue removeObjectAtIndex:0];
        [push_queue addObject:@[type, data ?: @""]];
    }
}

static char *push_strdup(NSString *s) {
    const char *u = s.UTF8String;
    return u ? strdup(u) : NULL;
}

/* an APNs payload ({"aps": {"alert": ...}, ...}) as the JSON the program reads */
static NSString *push_json(NSDictionary *userInfo) {
    NSMutableDictionary *data = [NSMutableDictionary dictionary];
    NSString *title = @"", *body = @"";
    for (id key in userInfo) {
        if (![key isKindOfClass:[NSString class]]) continue;
        if ([key isEqualToString:@"aps"]) {
            id alert = [userInfo[key] isKindOfClass:[NSDictionary class]] ? userInfo[key][@"alert"] : nil;
            if ([alert isKindOfClass:[NSString class]]) body = alert;
            else if ([alert isKindOfClass:[NSDictionary class]]) {
                if ([alert[@"title"] isKindOfClass:[NSString class]]) title = alert[@"title"];
                if ([alert[@"body"] isKindOfClass:[NSString class]]) body = alert[@"body"];
            }
        } else if ([NSJSONSerialization isValidJSONObject:@{key : userInfo[key]}]) {
            data[key] = userInfo[key];
        }
    }
    NSData *j = [NSJSONSerialization dataWithJSONObject:@{@"title" : title, @"body" : body, @"data" : data} options:0 error:nil];
    return j ? [[NSString alloc] initWithData:j encoding:NSUTF8StringEncoding] : @"{}";
}

@interface PhpnPushCenterDelegate : NSObject <UNUserNotificationCenterDelegate>
@end

@implementation PhpnPushCenterDelegate
- (void)userNotificationCenter:(UNUserNotificationCenter *)center
       willPresentNotification:(UNNotification *)notification
         withCompletionHandler:(void (^)(UNNotificationPresentationOptions))completionHandler {
    (void)center;
    if ([notification.request.trigger isKindOfClass:[UNPushNotificationTrigger class]]) {
        /* a remote notification while the app is in front: the program gets it (on_push), the system shows nothing */
        push_enqueue(@"m", push_json(notification.request.content.userInfo));
        completionHandler(UNNotificationPresentationOptionNone);
        return;
    }
    /* notify(): shown as a banner also in front (as ui_ios.m's own delegate does) */
    if (@available(iOS 14.0, *)) completionHandler(UNNotificationPresentationOptionBanner | UNNotificationPresentationOptionSound);
    else completionHandler(UNNotificationPresentationOptionAlert | UNNotificationPresentationOptionSound);
}

- (void)userNotificationCenter:(UNUserNotificationCenter *)center
    didReceiveNotificationResponse:(UNNotificationResponse *)response
             withCompletionHandler:(void (^)(void))completionHandler {
    (void)center;
    if ([response.notification.request.trigger isKindOfClass:[UNPushNotificationTrigger class]]) {
        push_enqueue(@"o", push_json(response.notification.request.content.userInfo));
    }
    completionHandler();
}
@end

static PhpnPushCenterDelegate *push_center_delegate;

/* main thread, at launch: before the launch finishes, so a tap that started the app is delivered */
static void push_setup(void) {
    push_lock = [NSObject new];
    push_center_delegate = [PhpnPushCenterDelegate new];
    [UNUserNotificationCenter currentNotificationCenter].delegate = push_center_delegate;
}

/* runtime/mod_push.c (program thread) */
char *phpn_ios_push_subscribe(void) {
    dispatch_async(dispatch_get_main_queue(), ^{
        UNUserNotificationCenter *c = [UNUserNotificationCenter currentNotificationCenter];
        [c requestAuthorizationWithOptions:(UNAuthorizationOptionAlert | UNAuthorizationOptionSound | UNAuthorizationOptionBadge)
                         completionHandler:^(BOOL granted, NSError *error) {
            if (!granted) push_enqueue(@"e", error ? error.localizedDescription : @"notification permission denied");
            /* the token is useful even without permission (silent notifications) */
            dispatch_async(dispatch_get_main_queue(), ^{ [UIApplication.sharedApplication registerForRemoteNotifications]; });
        }];
    });
    return phpn_ios_push_token();
}

char *phpn_ios_push_token(void) {
    @synchronized (push_lock) {
        return push_device_token ? push_strdup(push_device_token) : NULL;
    }
}

char *phpn_ios_push_poll(int *type) {
    @synchronized (push_lock) {
        if (!push_queue.count) return NULL;
        NSArray *e = push_queue[0];
        [push_queue removeObjectAtIndex:0];
        *type = [e[0] characterAtIndex:0];
        return push_strdup(e[1]);
    }
}
#endif

/* ---------- UIKit lifecycle ---------- */

@interface PhpnAppDelegate : UIResponder <UIApplicationDelegate>
@end

@implementation PhpnAppDelegate
- (BOOL)application:(UIApplication *)app didFinishLaunchingWithOptions:(NSDictionary *)options {
    (void)app; (void)options;
    setup_environment();
#ifdef PHPN_PUSH
    push_setup();
#endif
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

#ifdef PHPN_PUSH
- (void)application:(UIApplication *)app didRegisterForRemoteNotificationsWithDeviceToken:(NSData *)deviceToken {
    (void)app;
    const unsigned char *b = deviceToken.bytes;
    NSMutableString *hex = [NSMutableString stringWithCapacity:deviceToken.length * 2];
    for (NSUInteger i = 0; i < deviceToken.length; i++) [hex appendFormat:@"%02x", b[i]];
    BOOL changed;
    @synchronized (push_lock) {
        changed = ![hex isEqualToString:push_device_token ?: @""];
        push_device_token = [hex copy];
    }
    if (changed) push_enqueue(@"t", hex);
}

- (void)application:(UIApplication *)app didFailToRegisterForRemoteNotificationsWithError:(NSError *)error {
    (void)app;
    push_enqueue(@"e", [NSString stringWithFormat:@"APNs registration failed: %@", error.localizedDescription]);
}

/* silent notifications (content-available, background mode remote-notification); alerts come through the delegate above */
- (void)application:(UIApplication *)app didReceiveRemoteNotification:(NSDictionary *)userInfo
    fetchCompletionHandler:(void (^)(UIBackgroundFetchResult))completionHandler {
    (void)app;
    id aps = userInfo[@"aps"];
    if (!([aps isKindOfClass:[NSDictionary class]] && aps[@"alert"])) push_enqueue(@"m", push_json(userInfo));
    completionHandler(UIBackgroundFetchResultNewData);
}
#endif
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
