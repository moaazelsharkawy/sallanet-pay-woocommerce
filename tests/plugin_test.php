<?php
global $fails; // wp eval-file runs this inside a function, so check() needs the real global.
$fails = 0;
function check($c, $m) { global $fails; echo ($c ? "PASS " : "FAIL ") . $m . "\n"; if (!$c) $fails++; }
function hook($payload, $secret = 'whsec_test') {
  if (!array_key_exists('timestamp', $payload)) $payload['timestamp'] = gmdate('c');
  $raw = json_encode($payload);
  $r = new WP_REST_Request('POST', '/sallanet-pay/v1/webhook');
  $r->set_body($raw); $r->set_header('Content-Type', 'application/json');
  $r->set_header('X-Salla-Signature', hash_hmac('sha256', $raw, $secret));
  return rest_do_request($r);
}
function mkorder() {
  $o = wc_create_order(); $o->add_product(wc_get_product(10), 2); $o->set_currency('USD');
  $o->set_payment_method('sallanet_pay'); $o->calculate_totals(); $o->save(); return $o;
}
function mock() { return json_decode(file_get_contents('/tmp/wpt/mock/state.json'), true); }
function setst($tx, $status) { $s = mock(); $s['tx'][$tx]['status'] = $status; file_put_contents('/tmp/wpt/mock/state.json', json_encode($s)); }
$gw = WC()->payment_gateways()->payment_gateways()['sallanet_pay'];
check($gw && $gw->is_available(), 'gateway available');

// 1. checkout + webhook
$o = mkorder();
check(abs($o->get_total() - 20.74) < 0.001, 'order total 20.74');
$res = $gw->process_payment($o->get_id());
check($res['result'] === 'success' && str_starts_with($res['redirect'], 'https://mall.salla-shop.com/api-checkout/'), 'redirect to checkout');
$o = wc_get_order($o->get_id()); $tx = $o->get_meta('_sallanet_tx_id');
check($o->get_meta('_sallanet_coin_amount') === '41.4800000', 'coins = 20.74 / 0.5 (' . $o->get_meta('_sallanet_coin_amount') . ')');
$m = mock(); $last = end($m['log']);
check($last['body']['currency'] === 'pi' && $last['body']['amount'] == 41.48 && $last['origin'] === null, 'API got amount 41.48 pi, no origin');
check(str_contains($m['tx'][$tx]['success_url'], 'order-received'), 'success_url is order received page');

$bad = hook(['event'=>'payment.success','transaction_id'=>$tx,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'d1'], 'wrong');
check($bad->get_status() === 401, 'bad signature rejected 401');
check(!wc_get_order($o->get_id())->is_paid(), 'still unpaid after bad signature');

$mis = hook(['event'=>'payment.success','transaction_id'=>$tx,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'d0']);
check($mis->get_status() === 200 && !wc_get_order($o->get_id())->is_paid(), 'body says escrow, live status pending: not paid');
$old = hook(['event'=>'payment.success','transaction_id'=>$tx,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'d00','timestamp'=>gmdate('c', time() - 3600)]);
check($old->get_status() === 400, 'body older than 15 minutes refused');
check(hook(['event'=>'webhook.test','timestamp'=>null])->get_status() === 400, 'body with no time refused');
setst($tx, 'escrow');

$ok = hook(['event'=>'payment.success','transaction_id'=>$tx,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'d1']);
$o = wc_get_order($o->get_id());
check($ok->get_status() === 200 && $o->is_paid() && $o->has_status('processing'), 'paid via webhook -> processing');
$dup = hook(['event'=>'payment.success','transaction_id'=>$tx,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'d1']);
check(!empty($dup->get_data()['duplicate']), 'duplicate delivery skipped');
check(hook(['event'=>'webhook.test'])->get_status() === 200, 'webhook.test ok');
check(empty(hook(['event'=>'payment.success','transaction_id'=>'nope','status'=>'escrow','amount'=>1,'currency'=>'pi'])->get_data()['error']), 'unknown tx ignored with 200');

// 2. partial then full refund
$r = wc_create_refund(['order_id'=>$o->get_id(), 'amount'=>5.185, 'refund_payment'=>true]);
check(!is_wp_error($r), 'partial refund ok ' . (is_wp_error($r) ? $r->get_error_message() : ''));
$m = mock(); check(($m['tx'][$tx]['refunds'][0] ?? null) == 10.37, 'partial refund sent 10.37 pi (' . json_encode($m['tx'][$tx]['refunds'] ?? []) . ')');
$r = wc_create_refund(['order_id'=>$o->get_id(), 'amount'=>1, 'refund_payment'=>true]);
check(is_wp_error($r) && count(mock()['tx'][$tx]['refunds']) === 1, 'second refund blocked (one refund per tx)');
$o4 = mkorder(); $gw->process_payment($o4->get_id()); $tx4 = wc_get_order($o4->get_id())->get_meta('_sallanet_tx_id');
setst($tx4, 'escrow');
hook(['event'=>'payment.success','transaction_id'=>$tx4,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'f1']);
$r = wc_create_refund(['order_id'=>$o4->get_id(), 'amount'=>20.74, 'refund_payment'=>true]);
check(!is_wp_error($r) && mock()['tx'][$tx4]['refunds'][0] === 'full' && wc_get_order($o4->get_id())->has_status('refunded'), 'full refund sends no amount, order refunded');
hook(['event'=>'payment.refunded','transaction_id'=>$tx,'status'=>'refunded','amount'=>31.11,'currency'=>'pi','delivery_id'=>'d9']);
check(count(wc_get_order($o->get_id())->get_refunds()) === 1 && !wc_get_order($o->get_id())->has_status('refunded'), 'refund webhook does not double refund');

// 3. return page verification (no webhook) + release on complete
$o2 = mkorder(); $gw->process_payment($o2->get_id()); $o2 = wc_get_order($o2->get_id()); $tx2 = $o2->get_meta('_sallanet_tx_id');
$gw->verify_on_return($o2->get_id());
check(!wc_get_order($o2->get_id())->is_paid(), 'return page while pending stays unpaid');
setst($tx2, 'escrow');
$n = count(mock()['log']); $gw->verify_on_return($o2->get_id());
check(count(mock()['log']) === $n, 'a return page opened again within 5 seconds asks nothing');
delete_transient('sallanet_pay_ask_' . $o2->get_id());
$gw->verify_on_return($o2->get_id());
$o2 = wc_get_order($o2->get_id());
check($o2->is_paid(), 'return page marks paid when escrow');
$o2->update_status('completed');
check(mock()['tx'][$tx2]['status'] === 'confirmed', 'completed order released escrow');

// 4. external refund marks order refunded
$o3 = mkorder(); $gw->process_payment($o3->get_id()); $tx3 = wc_get_order($o3->get_id())->get_meta('_sallanet_tx_id');
setst($tx3, 'escrow');
hook(['event'=>'payment.success','transaction_id'=>$tx3,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'e1']);
setst($tx3, 'refunded');
hook(['event'=>'payment.refunded','transaction_id'=>$tx3,'status'=>'refunded','amount'=>41.48,'currency'=>'pi','delivery_id'=>'e2']);
check(wc_get_order($o3->get_id())->has_status('refunded'), 'external refund -> refunded');
setst($tx3, 'escrow');
hook(['event'=>'payment.success','transaction_id'=>$tx3,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'e3']);
check(wc_get_order($o3->get_id())->has_status('refunded'), 'payment message never reopens a refunded order');
$o5 = mkorder(); $gw->process_payment($o5->get_id()); $tx5 = wc_get_order($o5->get_id())->get_meta('_sallanet_tx_id');
setst($tx5, 'escrow');
hook(['event'=>'payment.success','transaction_id'=>$tx5,'status'=>'escrow','amount'=>41.48,'currency'=>'pi','delivery_id'=>'g1']);
$s = mock(); $s['tx'][$tx5]['amount'] = 31.48; file_put_contents('/tmp/wpt/mock/state.json', json_encode($s)); // the server keeps the rest
hook(['event'=>'payment.refunded','transaction_id'=>$tx5,'status'=>'escrow','amount'=>10,'currency'=>'pi','delivery_id'=>'g2']);
check(wc_get_order($o5->get_id())->has_status('processing'), 'external partial refund only adds note');

// 5. pricing
$gw->update_option('pricing', 'fixed'); $gw->update_option('fixed_rate', '50');
check($gw->to_coin(100, 'USD') == 2.0, 'bare number applies to store currency (USD)');
$gw->update_option('fixed_rate', "EGP=50\nusd: 1,5\nbad line");
check($gw->to_coin(100, 'EGP') == 2.0 && $gw->to_coin(3, 'USD') == 2.0 && $gw->to_coin(1, 'EUR') == 0, 'per currency rates EGP=50 usd:1,5, unknown EUR refused');
$gw->update_option('pricing', 'direct');
check($gw->to_coin(3.3333333, 'PI') == 3.3333333, 'order in PI never converted');
check($gw->to_coin(100, 'EGP') == 2.0, 'fixed rate used in direct mode too');
$gw->update_option('fixed_rate', ''); $gw->update_option('pricing', 'usd_live');
check($gw->to_coin(10, 'EGP') == 0 && $gw->to_coin(1, 'USD') == 2.0, 'usd_live: USD live, EGP refused without rate');
$gw->update_option('fixed_rate', 'EGP=25');
check($gw->to_coin(50, 'EGP') == 2.0 && $gw->to_coin(1, 'USD') == 2.0, 'usd_live plus EGP fixed rate (currency switcher)');

// 6. admin only fields
set_current_screen('woocommerce_page_wc-settings');
$mgr = wp_insert_user(['user_login'=>'mgr'.wp_rand(), 'user_pass'=>'x', 'role'=>'shop_manager']);
wp_set_current_user($mgr);
$g2 = new Sallanet_Pay_Gateway();
$f = $g2->get_form_fields();
check(!isset($f['api_key'], $f['webhook_secret']) && $f['locked_api_key']['type'] === 'title' && isset($f['title']), 'shop manager sees no key fields');
ob_start(); $g2->admin_options(); $html = ob_get_clean();
check(!str_contains($html, 'test_key') && !str_contains($html, 'whsec_test'), 'key and secret not in shop manager page');
$_POST = ['woocommerce_sallanet_pay_enabled'=>'1', 'woocommerce_sallanet_pay_api_key'=>'hacked', 'woocommerce_sallanet_pay_title'=>'T2', 'woocommerce_sallanet_pay_coin'=>'pi', 'woocommerce_sallanet_pay_pricing'=>'usd_live'];
$g2->process_admin_options();
$saved = get_option('woocommerce_sallanet_pay_settings');
check($saved['api_key'] === 'test_key' && $saved['webhook_secret'] === 'whsec_test' && $saved['title'] === 'T2', 'shop manager save keeps key and secret');
$rest = function ($method, $body = null) { $q = new WP_REST_Request($method, '/wc/v3/payment_gateways/sallanet_pay'); if ($body) $q->set_body_params($body); return rest_do_request($q); };
$got = $rest('GET');
check($got->get_status() === 200 && !str_contains(wp_json_encode($got->get_data()), 'test_key') && !str_contains(wp_json_encode($got->get_data()), 'whsec_test'), 'REST API gives a shop manager no key and no secret');
$rest('PUT', ['settings'=>['webhook_secret'=>'evil', 'api_key'=>'evil', 'api_base'=>'https://evil.test', 'release_on_complete'=>'no', 'fixed_rate'=>'EGP=30']]);
$saved = get_option('woocommerce_sallanet_pay_settings');
check($saved['webhook_secret'] === 'whsec_test' && $saved['api_key'] === 'test_key' && $saved['api_base'] === 'http://127.0.0.1:8891' && $saved['release_on_complete'] === 'yes' && $saved['fixed_rate'] === 'EGP=30', 'REST API: shop manager changes the rate only');
wp_set_current_user(1);
check(($rest('GET')->get_data()['settings']['api_key']['value'] ?? '') === 'test_key', 'REST API still works for an administrator');
$g3 = new Sallanet_Pay_Gateway();
check($g3->get_form_fields()['api_key']['type'] === 'password', 'administrator sees key field');
$_POST = [];
wp_set_current_user(0);

// 7. what the server says decides, and no payment is lost
$gw->init_settings();
$pay = function ($o) use ($gw) { $gw->process_payment($o->get_id()); return wc_get_order($o->get_id())->get_meta('_sallanet_tx_id'); };
$say = function ($event, $tx, $more = []) { return hook($more + ['event'=>$event, 'transaction_id'=>$tx, 'status'=>'escrow', 'amount'=>41.48, 'currency'=>'pi', 'delivery_id'=>wp_generate_uuid4()]); };
$at = function ($o) { return wc_get_order($o->get_id()); };
$notes = function ($o) { return implode(' | ', array_map(fn($n) => $n->content, wc_get_order_notes(['order_id'=>$o->get_id()]))); };

$o = mkorder(); $tx = $pay($o); $o = $at($o); $o->add_product(wc_get_product(10), 20); $o->calculate_totals(); $o->save();
setst($tx, 'escrow'); $say('payment.success', $tx);
check($at($o)->has_status('on-hold') && str_contains($notes($o), '228.14'), 'total raised after the payment page opened: on hold, not paid');
$say('payment.confirmed', $tx);
check($at($o)->has_status('on-hold'), 'a second message does not move it');
check($gw->can_refund_order($at($o)), 'the held order can be refunded');

$o = mkorder(); $tx = $pay($o); $say('payment.confirmed', $tx, ['status'=>'confirmed']);
check($at($o)->has_status('pending'), 'confirmed message while the live status is pending: not paid');
setst($tx, 'escrow'); $say('payment.success', $tx); $say('payment.refunded', $tx, ['status'=>'refunded']);
check($at($o)->has_status('processing') && !str_contains($notes($o), 'refund of'), 'refunded message while the money is still held: nothing changes');

$o = mkorder(); $tx = $pay($o); setst($tx, 'escrow');
add_filter('pre_http_request', $down = fn() => new WP_Error('x', 'down'));
$r1 = $say('payment.success', $tx, ['delivery_id'=>'same']); remove_filter('pre_http_request', $down);
check($r1->get_status() === 503, 'no answer from sallanet: asks the sender to try again');
$say('payment.success', $tx, ['delivery_id'=>'same']);
check($at($o)->has_status('processing'), 'the same delivery is taken when it comes again');

$o = mkorder(); $t1 = $pay($o); $t2 = $pay($o); check($t1 !== $t2, 'two checkouts for one order');
setst($t1, 'escrow'); $say('payment.success', $t1);
check($at($o)->has_status('processing') && $at($o)->get_meta('_sallanet_tx_id') === $t1, 'paid from the first page: the order is paid with it');
setst($t2, 'escrow'); $say('payment.success', $t2); $say('payment.success', $t2);
check(substr_count($notes($o), 'paid again') === 1, 'the second payment is written once for the merchant to refund');
setst($t2, 'refunded'); $say('payment.refunded', $t2, ['status'=>'refunded']);
check($at($o)->has_status('processing'), 'refund of the second payment leaves the order paid');

$o = mkorder(); $tx = $pay($o); setst($tx, 'escrow'); $res = $gw->process_payment($o->get_id());
check($at($o)->has_status('processing') && str_contains($res['redirect'], 'order-received'), 'pay again on a paid order opens no second checkout');

$o = mkorder(); $tx = $pay($o); $o = $at($o); $o->set_payment_method('bacs'); $o->set_status('on-hold'); $o->save();
setst($tx, 'escrow'); $say('payment.success', $tx);
check($at($o)->has_status('processing') && $at($o)->get_payment_method() === 'sallanet_pay', 'paid after picking another method: the order is paid');

$o = mkorder(); $tx = $pay($o); setst($tx, 'escrow');
check((bool) wp_next_scheduled('sallanet_pay_recheck', [$o->get_id(), $tx, 1]), 'a later check is planned');
do_action('sallanet_pay_recheck', $o->get_id(), $tx, 1);
check($at($o)->has_status('processing'), 'the later check marks it paid with no message at all');
$o = mkorder(); $tx = $pay($o); add_filter('pre_http_request', $down); do_action('sallanet_pay_recheck', $o->get_id(), $tx, 1); do_action('sallanet_pay_recheck', $o->get_id(), $tx, 3); remove_filter('pre_http_request', $down);
check(wp_next_scheduled('sallanet_pay_recheck', [$o->get_id(), $tx, 2]) && !wp_next_scheduled('sallanet_pay_recheck', [$o->get_id(), $tx, 4]), 'no answer: planned again, 3 times at most');

// An order from 0.5.1: no payments list.
$o = mkorder(); $tx = $pay($o); $o = $at($o); $o->delete_meta_data('_sallanet_payments'); $o->delete_meta_data('_sallanet_tx_ref'); $o->save();
setst($tx, 'escrow'); $say('payment.success', $tx);
check($at($o)->has_status('processing'), 'an order opened by the older version is still settled');
$o = $at($o); $o->delete_meta_data('_sallanet_settled_tx'); $o->save(); $say('payment.confirmed', $tx);
check(!str_contains($notes($o), 'paid again'), 'and is not read as a second payment');
$o = $at($o); $o->delete_meta_data('_sallanet_settled_tx'); $o->save();
setst($tx, 'refunded'); $say('payment.refunded', $tx, ['status'=>'refunded']);
check($at($o)->has_status('refunded'), 'and a refund from sallanet reaches it');

update_option('woocommerce_price_num_decimals', 4);
$o = wc_create_order(); $fee = new WC_Order_Item_Fee(); $fee->set_total('0.005'); $o->add_item($fee); $o->set_currency('PI'); $o->set_payment_method('sallanet_pay'); $o->calculate_totals(); $o->save();
$tx = $pay($o); setst($tx, 'escrow'); $say('payment.success', $tx, ['amount'=>0.005]);
$r = wc_create_refund(['order_id'=>$o->get_id(), 'amount'=>'0.001', 'refund_payment'=>true]);
check(!is_wp_error($r) && mock()['tx'][$tx]['refunds'] === [0.001], 'a small part refund is not sent as a full one');
update_option('woocommerce_price_num_decimals', 2);

$base = function ($b) { $c = new Sallanet_Pay_API('k', $b); $p = new ReflectionProperty($c, 'base'); $p->setAccessible(true); return $p->getValue($c); };
check($base('http://x.test/v1/') === 'https://x.test/v1' && $base('') === Sallanet_Pay_API::DEFAULT_BASE && $base('http://localhost:80') === 'http://localhost:80', 'the key goes over https only');
echo $fails ? "\n$fails FAILED\n" : "\nALL PASS\n";
