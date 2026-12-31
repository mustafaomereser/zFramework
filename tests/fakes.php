<?php

/**
 * php terminal tests run fakes
 *
 * cURL::fake(), Mail::fake() and Queue::fake(): what a test of an application uses
 * to have nothing leave the process, and to see what would have.
 */

use zFramework\Core\Facades\cURL;
use zFramework\Core\Facades\Mail;
use zFramework\Core\Facades\Queue;

class ZfTestFakeJob
{
    public static array $ran = [];
    public function handle(array $payload): void { self::$ran[] = $payload['n']; }
    public function other(array $payload): void { self::$ran[] = 'other'; }
}

$send = fn(cURL $request) => $request->send(fn($body, $info, $error) => [$body, $info['http_code'], $info['headers'], $error['error_no']]);

test('cURL: the first pattern that matches answers, whatever the answer is written as', function () use ($send) {
    $calls = 0;
    cURL::fake([
        'api.zf-test.invalid/charge' => ['id' => 7],
        'api.zf-test.invalid/*'      => cURL::answer('nope', 422, ['X-Why' => 'limit']),
        'https://*.invalid/gone'     => 410,
        'slow.zf-test.invalid/*'     => cURL::failure(),
        'again.zf-test.invalid'      => function (array $request) use (&$calls) { return ++$calls < 2 ? cURL::failure('refused', 7) : "try $calls {$request['method']}"; },
    ]);

    same(['{"id":7}', 200, ['content-type' => 'application/json'], 0], $send(cURL::set('https://api.zf-test.invalid/charge?x=1')));
    same(['nope', 422, ['x-why' => 'limit'], 0], $send(cURL::set('https://api.zf-test.invalid/refund')));
    same(410, $send(cURL::set('https://a.zf-test.invalid/gone'))[1]);
    same([false, 0, [], 28], $send(cURL::set('http://slow.zf-test.invalid/x')));
    same([false, 0, [], 7], $send(cURL::set('http://again.zf-test.invalid')));
    same('try 2 POST', cURL::set('http://again.zf-test.invalid')->post(['a' => 1])->send(), 'without a callback, the body');
});

test('cURL: what went out can be read, and a url nobody thought of is an error', function () {
    cURL::fake(['bank.zf-test.invalid/*' => '']);
    cURL::set('https://bank.zf-test.invalid/a')->method('PUT')->headers(['Idempotency-Key' => 'k1'])->post('{"n":1}')->send();
    cURL::set('https://bank.zf-test.invalid/b')->send();

    same(2, count(cURL::sent()));
    [$put] = cURL::sent('bank.zf-test.invalid/a');
    same(['PUT', 'k1', '{"n":1}'], [$put['method'], $put['headers']['idempotency-key'], $put['body']]);

    contains('GET https://elsewhere.zf-test.invalid', throws(\RuntimeException::class, fn() => cURL::set('https://elsewhere.zf-test.invalid')->send())->getMessage());

    cURL::fake();
    same('', cURL::set('https://anything.zf-test.invalid')->send(), 'no patterns: an empty 200 for everything');
    same(1, count(cURL::sent()), 'each fake() starts over');

    cURL::fake(null);
    same(false, cURL::set('http://127.0.0.1:1')->send(), 'and off means off');
    same([], cURL::sent());
});

test('Mail: nothing is sent, recipients do not leak into the next', function () {
    Mail::fake();
    truthy(Mail::to('a@zf-test.invalid')->cc('c@zf-test.invalid')->send(['subject' => 'Hello', 'message' => '<b>x</b>']));
    truthy(Mail::to('b@zf-test.invalid')->sendNow(['subject' => 'Now']));

    same(2, count(Mail::sent()));
    [$first] = Mail::sent('c@zf-test.invalid');
    same([['a@zf-test.invalid'], ['c@zf-test.invalid'], '<b>x</b>'], [$first['to'], $first['cc'], $first['message']]);
    truthy(str_ends_with($first['subject'], 'Hello'));
    same([[], []], [Mail::sent('b@zf-test.invalid')[0]['cc'], Mail::sent('nobody@zf-test.invalid')]);
    throws(\Exception::class, fn() => Mail::send(['subject' => 'to nobody']));
    Mail::fake(false);
    same([], Mail::sent());
});

test('Queue: a push is noted and not run, a key counts once, and a noted job can be run', function () {
    Queue::fake();
    truthy(Queue::available());
    same(true, Queue::push([ZfTestFakeJob::class, 'handle'], ['n' => 1], 'mails', 60, 'order-1'));
    same(false, Queue::push([ZfTestFakeJob::class, 'handle'], ['n' => 2], key: 'order-1'));
    Queue::push('ZfTestFakeJob@other');
    same([], ZfTestFakeJob::$ran);

    same(2, count(Queue::pushed(ZfTestFakeJob::class)));
    same([], Queue::pushed('ZfTestSomethingElse'));
    [$job] = Queue::pushed([ZfTestFakeJob::class, 'handle']);
    same([['n' => 1], 'mails', 60, 'order-1'], [$job['payload'], $job['queue'], $job['delay'], $job['key']]);

    Queue::run($job);
    same([1], ZfTestFakeJob::$ran);
    Queue::fake(false);
    same([], Queue::pushed());
});
