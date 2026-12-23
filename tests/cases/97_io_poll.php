<?php
// phpn-test: native-only (Io\Poll on Unix socket pairs)
[$r, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$ctx = new Io\Poll\Context();
$rw = $ctx->add(new StreamPollHandle($r), [Io\Poll\Event::Read], 'reader');
$ww = $ctx->add(new StreamPollHandle($w), [Io\Poll\Event::Write], 'writer');
$show = function (array $ws) {
    $out = [];
    foreach ($ws as $x) {
        $out[] = $x->getData() . ':' . implode('|', array_map(fn ($e) => $e->name, $x->getTriggeredEvents()));
    }
    sort($out);
    echo count($ws), ' ', implode(' ', $out), "\n";
};
$show($ctx->wait(Time\Duration::fromSeconds(0)));
fwrite($w, "ping");
$show($ctx->wait(Time\Duration::fromMilliseconds(200)));
var_dump(fread($r, 10));

// a duplicate handle, a one-shot watcher, an inactive watcher
try { $ctx->add(new StreamPollHandle($w), [Io\Poll\Event::Write]); } catch (Io\Poll\HandleAlreadyWatchedException $e) { echo $e->getMessage(), "\n"; }
$ww->remove();
var_dump($ww->isActive());
try { $ww->modifyEvents([Io\Poll\Event::Read]); } catch (Io\Poll\InactiveWatcherException $e) { echo $e->getMessage(), "\n"; }
$rw->modifyEvents([Io\Poll\Event::Read, Io\Poll\Event::OneShot]);
fwrite($w, "a");
$show($ctx->wait(Time\Duration::fromMilliseconds(200)));
fread($r, 10);
fwrite($w, "b");
$show($ctx->wait(Time\Duration::fromSeconds(0)));
$rw->modifyEvents([Io\Poll\Event::Read]);
$show($ctx->wait(Time\Duration::fromMilliseconds(200)));

// closing the stream retires its watcher
fclose($r);
var_dump($rw->isActive());
$rw->remove();
try { $ctx->wait(Time\Duration::fromSeconds(1)->negate()); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
try { $ctx->wait(maxEvents: 0); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
try { new Io\Poll\Context(Io\Poll\Backend::WSAPoll); } catch (Io\Poll\BackendUnavailableException $e) { echo $e->getMessage(), "\n"; }
var_dump($ctx);
