/* phpn UI: {map} as a native MapKit map (MKMapView) on iOS (ui_ios.m) and macOS (ui_cocoa.m).
 * Compiled with ARC on both (bin/phpn adds -fobjc-arc for this file; Xcode projects use ARC by default).
 *
 * The widget (lib/View.php Map) sends {lat, lng, zoom, markers: [{lat, lng, label?, color?} | null ...]}; zoom is the
 * slippy-map zoom level (256-point tiles, Web Mercator) the phpn-drawn map uses, so a box of w x h points at zoom z
 * shows the MKMapRect of w x h * (world / (256 * 2^z)) map points around the center. The map reports back:
 *   "move"   {"lat":..,"lng":..,"zoom":..} once the user has panned or zoomed it (not for the regions set here);
 *   "marker" the index of the tapped marker in markers.
 * A region the app sets again (its echo of a "move") is ignored when it is within rounding of the shown one, so a
 * pan by the user is not undone. Markers are MKMarkerAnnotationViews (the label as their title, color as the tint). */
#import <MapKit/MapKit.h>
#import <objc/runtime.h>

#include "ui_image.h"

#include <math.h>
#include <stdio.h>
#include <string.h>

#if TARGET_OS_IPHONE
#define PvColor UIColor
#else
#define PvColor NSColor
#endif

@interface PhpnPin : NSObject <MKAnnotation>
@property (nonatomic) CLLocationCoordinate2D coordinate;
@property (nonatomic, copy) NSString *title;
@property (nonatomic) NSInteger index;
@property (nonatomic) long color; /* 0xRRGGBB, -1: the default */
@end

@implementation PhpnPin
@end

@interface PhpnMapState : NSObject <MKMapViewDelegate>
@property (nonatomic) int64_t pid;
@property (nonatomic, copy) NSString *markers; /* the markers JSON last applied */
@property (nonatomic) double lat, lng, zoom;   /* the region last set here or reported to the app */
@property (nonatomic) double w, h;             /* the box it was set for */
@property (nonatomic) BOOL placed;
@end

static const void *state_key = &state_key;

/* the zoom level of what the map shows (fractional) */
static double map_zoom(MKMapView *m) {
    double w = m.bounds.size.width, mw = m.visibleMapRect.size.width;
    return w > 0 && mw > 0 ? log2(MKMapSizeWorld.width * w / (256.0 * mw)) : 0;
}

@implementation PhpnMapState
- (MKAnnotationView *)mapView:(MKMapView *)m viewForAnnotation:(id<MKAnnotation>)a {
    if (![a isKindOfClass:[PhpnPin class]]) return nil;
    MKMarkerAnnotationView *v = (MKMarkerAnnotationView *)[m dequeueReusableAnnotationViewWithIdentifier:@"phpn"];
    if (v) v.annotation = a;
    else v = [[MKMarkerAnnotationView alloc] initWithAnnotation:a reuseIdentifier:@"phpn"];
    PhpnPin *p = (PhpnPin *)a;
    v.markerTintColor = p.color >= 0 ? [PvColor colorWithRed:((p.color >> 16) & 255) / 255.0 green:((p.color >> 8) & 255) / 255.0
                                                          blue:(p.color & 255) / 255.0 alpha:1]
                                     : nil;
    v.titleVisibility = MKFeatureVisibilityVisible;
    v.canShowCallout = NO;
    return v;
}

- (void)mapView:(MKMapView *)m didSelectAnnotationView:(MKAnnotationView *)v {
    id<MKAnnotation> a = v.annotation;
    if (![(NSObject *)a isKindOfClass:[PhpnPin class]]) return;
    char idx[24];
    snprintf(idx, sizeof idx, "%ld", (long)((PhpnPin *)a).index);
    [m deselectAnnotation:a animated:NO];
    ui_pview_emit(self.pid, "marker", idx);
}

- (void)mapView:(MKMapView *)m regionDidChangeAnimated:(BOOL)animated {
    (void)animated;
    if (!self.placed || m.bounds.size.width < 1 || m.bounds.size.height < 1) return;
    CLLocationCoordinate2D c = m.centerCoordinate;
    double z = map_zoom(m);
    /* the region set by ui_mapkit_apply (MapKit may fit it slightly): not a move. Tolerances: a hundredth of a
     * zoom level, a tenth of a point at the current zoom */
    double pt = 360.0 / (256.0 * pow(2, z)); /* degrees of longitude per point */
    if (fabs(z - self.zoom) < 0.01 && fabs(c.longitude - self.lng) < pt * 0.1 &&
        fabs(c.latitude - self.lat) < pt * 0.1 * cos(c.latitude * M_PI / 180) + 1e-9)
        return;
    /* rounded as the widget rounds its props, so its echo matches */
    self.lat = round(c.latitude * 1e6) / 1e6;
    self.lng = round(c.longitude * 1e6) / 1e6;
    self.zoom = round(z * 100) / 100;
    char json[128];
    snprintf(json, sizeof json, "{\"lat\":%.6f,\"lng\":%.6f,\"zoom\":%.2f}", self.lat, self.lng, self.zoom);
    ui_pview_emit(self.pid, "move", json);
}
@end

void *ui_mapkit_create(int64_t vid) {
    MKMapView *m = [[MKMapView alloc] initWithFrame:CGRectMake(0, 0, 1, 1)];
    PhpnMapState *st = [[PhpnMapState alloc] init];
    st.pid = vid;
    m.delegate = st; /* weak: the associated object keeps it */
    objc_setAssociatedObject(m, state_key, st, OBJC_ASSOCIATION_RETAIN_NONATOMIC);
#if !TARGET_OS_IPHONE
    m.showsZoomControls = YES;
#endif
    return (void *)CFBridgingRetain(m);
}

static double num(NSDictionary *o, NSString *k, double d) {
    id v = o[k];
    return [v isKindOfClass:[NSNumber class]] ? [v doubleValue] : d;
}

void ui_mapkit_apply(void *map, const char *props, double w, double h) {
    MKMapView *m = (__bridge MKMapView *)map;
    PhpnMapState *st = objc_getAssociatedObject(m, state_key);
    if (!m || !st) return;
    NSData *data = [NSData dataWithBytes:props ? props : "{}" length:props ? strlen(props) : 2];
    NSDictionary *o = [NSJSONSerialization JSONObjectWithData:data options:0 error:NULL];
    if (![o isKindOfClass:[NSDictionary class]]) o = @{};

    /* markers: replaced when they changed */
    NSArray *mk = [o[@"markers"] isKindOfClass:[NSArray class]] ? o[@"markers"] : @[];
    NSData *mj = [NSJSONSerialization dataWithJSONObject:mk options:0 error:NULL];
    NSString *ms = mj ? [[NSString alloc] initWithData:mj encoding:NSUTF8StringEncoding] : @"[]";
    if (![ms isEqualToString:st.markers ?: @""]) {
        st.markers = ms;
        NSMutableArray *old = [NSMutableArray array];
        for (id a in m.annotations)
            if ([a isKindOfClass:[PhpnPin class]]) [old addObject:a];
        [m removeAnnotations:old];
        NSMutableArray *pins = [NSMutableArray array];
        [mk enumerateObjectsUsingBlock:^(id e, NSUInteger i, BOOL *stop) {
            (void)stop;
            if (![e isKindOfClass:[NSDictionary class]] || ![e[@"lat"] isKindOfClass:[NSNumber class]] ||
                ![e[@"lng"] isKindOfClass:[NSNumber class]])
                return;
            PhpnPin *p = [[PhpnPin alloc] init];
            p.coordinate = CLLocationCoordinate2DMake([e[@"lat"] doubleValue], [e[@"lng"] doubleValue]);
            p.title = [e[@"label"] isKindOfClass:[NSString class]] ? e[@"label"] : nil;
            p.index = (NSInteger)i;
            p.color = [e[@"color"] isKindOfClass:[NSNumber class]] ? [e[@"color"] longValue] : -1;
            [pins addObject:p];
        }];
        [m addAnnotations:pins];
    }

    /* the region: set when the app asks for another one (not its echo of a move) or the box changed */
    double lat = fmax(-85.05112878, fmin(85.05112878, num(o, @"lat", 0)));
    double lng = num(o, @"lng", 0), zoom = fmax(0, fmin(19, num(o, @"zoom", 2)));
    BOOL moved = !st.placed || fabs(lat - st.lat) > 1e-6 || fabs(lng - st.lng) > 1e-6 || fabs(zoom - st.zoom) > 0.005;
    BOOL resized = fabs(w - st.w) > 0.5 || fabs(h - st.h) > 0.5;
    if ((moved || resized) && w >= 1 && h >= 1) {
        st.lat = lat;
        st.lng = lng;
        st.zoom = zoom;
        st.w = w;
        st.h = h;
        st.placed = YES;
        double k = MKMapSizeWorld.width / (256.0 * pow(2, zoom)); /* map points per point */
        MKMapPoint c = MKMapPointForCoordinate(CLLocationCoordinate2DMake(lat, lng));
        [m setVisibleMapRect:MKMapRectMake(c.x - w * k / 2, c.y - h * k / 2, w * k, h * k) animated:NO];
    }
}

void ui_mapkit_destroy(void *map) {
    if (!map) return;
    MKMapView *m = (MKMapView *)CFBridgingRelease(map);
    m.delegate = nil;
    [m removeFromSuperview];
}

/* ---------- map tiles over HTTP (ui_tiles.c) for the maps phpn draws (tiles=): NSURLSession, on the worker thread ---------- */
static bool ns_http_get(const char *url, const char *ua, UiHttpResult *r) {
    @autoreleasepool {
        NSString *us = [NSString stringWithUTF8String:url];
        NSURL *u = us ? [NSURL URLWithString:us] : nil;
        if (!u) {
            snprintf(r->err, sizeof r->err, "bad URL");
            return false;
        }
        NSMutableURLRequest *req = [NSMutableURLRequest requestWithURL:u cachePolicy:NSURLRequestUseProtocolCachePolicy timeoutInterval:20];
        [req setValue:([NSString stringWithUTF8String:ua] ?: @"phpn") forHTTPHeaderField:@"User-Agent"];
        dispatch_semaphore_t done = dispatch_semaphore_create(0);
        __block NSData *body = nil;
        __block NSHTTPURLResponse *resp = nil;
        __block NSString *err = nil;
        NSURLSessionDataTask *t = [[NSURLSession sharedSession] dataTaskWithRequest:req
                                                                  completionHandler:^(NSData *d, NSURLResponse *res, NSError *e) {
                                                                      body = d;
                                                                      resp = [res isKindOfClass:[NSHTTPURLResponse class]] ? (NSHTTPURLResponse *)res : nil;
                                                                      err = e.localizedDescription;
                                                                      dispatch_semaphore_signal(done);
                                                                  }];
        [t resume];
        dispatch_semaphore_wait(done, DISPATCH_TIME_FOREVER);
        if (!resp) {
            snprintf(r->err, sizeof r->err, "%s", err ? err.UTF8String : "no answer");
            return false;
        }
        r->status = (int)resp.statusCode;
        [resp.allHeaderFields enumerateKeysAndObjectsUsingBlock:^(id k, id v, BOOL *stop) {
            (void)stop;
            const char *c = [NSString stringWithFormat:@"%@: %@", k, v].UTF8String;
            if (c) ui_http_header(r, c, strlen(c));
        }];
        if (body.length) ui_http_append(r, body.bytes, body.length);
        return true;
    }
}

/* before main(): the platform's HTTP client replaces ui_tiles.c's libcurl default (iOS has no libcurl) */
__attribute__((constructor)) static void ns_http_install(void) { ui_http_get_hook = ns_http_get; }
