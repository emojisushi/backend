<?php

namespace Layerok\Restapi\Http\Controllers;

use Composer\Semver\Comparator;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Validator;
use Layerok\Basecode\Classes\Receipt;
use Layerok\PosterPos\Classes\OnlineOrderStatus;
use Layerok\PosterPos\Classes\Promotions\PosterPromotionService;
use Layerok\PosterPos\Classes\ServiceMode;
use Layerok\PosterPos\Classes\ShippingMethodCode;
use Layerok\PosterPos\Classes\SpotStockService;
use Layerok\PosterPos\Models\Spot;
use Layerok\PosterPos\Models\Settings as PosterSettings;
use Layerok\PosterPos\Models\User;
use Layerok\RestApi\Models\OrderSettings;
use Layerok\Restapi\Services\BonusService;
use October\Rain\Exception\ValidationException;
use OFFLINE\Mall\Classes\Utils\Money;
use OFFLINE\Mall\Models\Currency;
use OFFLINE\Mall\Models\PaymentMethod;
use Layerok\PosterPos\Models\ShippingMethod;
use Layerok\PosterPos\Models\PosterAccount;
use Layerok\PosterPos\Models\PosterPromotion;
use OFFLINE\Mall\Models\Product;
use poster\src\PosterApi;
use Telegram\Bot\Api;
use Layerok\RestApi\Models\Settings;
use Layerok\PosterPos\Models\Address;
use Layerok\PosterPos\Models\AddressSettings;
use Layerok\PosterPos\Models\Area;
use Layerok\PosterPos\Models\OnlineOrder;
use WayForPay\SDK\Domain\Product as WayForPayProduct;
use WayForPay\SDK\Wizard\PurchaseWizard;
use Maksa988\WayForPay\Collection\ProductCollection;
use Maksa988\WayForPay\Domain\Client;
use Maksa988\WayForPay\Facades\WayForPay;
use Layerok\PosterPos\Models\WayforpaySettings;
use WayForPay\SDK\Credential\AccountSecretCredential;
use Illuminate\Support\Facades\Http;
use WayForPay\SDK\Helper\SignatureHelper;

class OrderControllerV2 extends Controller
{
    const DEFAULT_POSTER_ACCOUNT_NAME = 'emoji-bar2';

    public function place(): JsonResponse
    {
        // to make wayforpay order unique
        $add_to_poster_id = 0;
        $data = post();
        $this->validate($data);

        $jwtGuard = app('JWTGuard');

        $rainlablUser = $jwtGuard->user();

        $isAddressSystem = AddressSettings::get('enable_address_system');

        $cart = request('cart');

        if (!$cart || (is_array($cart) && count($cart) < 1)) {
            throw new ValidationException([trans('layerok.restapi::validation.cart_empty')]);
        }

        // todo: micro optimization. Query the user only if the spot is temporarily unavailable
        /** @var User | null $user */
        $user = $rainlablUser ? User::find($rainlablUser->id) : null;

        /**
         * @var Spot $spot
         */
        $spot = Spot::find($data['spot_id']);

        $shippingMethod = ShippingMethod::where('id', $data['shipping_method_id'])->first();
        $address = null;
        $address_id = $data['address'] ?? null;
        $mode = ServiceMode::ON_SITE;
        $area = null;
        $clientAddress = null;
        $delivery_time = $spot->wait_minutes_spot ?? 0; //if takeaway
        if ($shippingMethod->code === ShippingMethodCode::COURIER) {
            $spotId = null;
            $mode = ServiceMode::COURIER;
            if ($isAddressSystem) {
                $address = Address::find($data['address']);
                $areas = Area::all();
                foreach ($areas as $lArea) {
                    if (
                        $this->pointInPolygon(
                            $address->lat,
                            $address->lon,
                            $lArea['coords']
                        )
                    ) {
                        $area = $lArea;

                        $spotId = $lArea['spot_id'];
                        break;
                    }
                }
                $spot = Spot::find($spotId);
                $delivery_time = $spot->wait_minutes_delivery + $area["delivery_minutes"];
                // $incomingOrder['spot_id'] = $spot->tablet->tablet_id;
                // Structured copy of the same address, which is what Poster stores as
                // a real delivery address and returns with coordinates for the map.
                $clientAddress = $this->buildClientAddress($address, $spot, $data);
                $address = $this->formatDeliveryAddress($address, $spot, $data);
                $data['address'] = $address;
            } else {
                $address = $data['address'] ?? null;
            }
        }

        if ($spot->temporarily_unavailable && !($user && $user->isCallCenterAdmin())) {
            // admins are allowed to bypass this check
            throw new \ValidationException([trans('layerok.restapi::validation.temporarily_unavailable')]);
        }
        $poster_account = $spot->tablet->poster_account;

        $paymentMethod = PaymentMethod::where('id', $data['payment_method_id'])->first();

        if ($paymentMethod->code === 'wayforpay' && $shippingMethod->code !== ShippingMethodCode::COURIER) {
            throw new \ValidationException(['error' => 'Online payment is available only for a courier']);
        }

        $products = Product::with([
            'poster_accounts',
            'categories'
        ])->whereIn('id', collect($cart['items'])->map(fn($item) => $item['id']))->get();

        /** @var Collection $posterProducts */
        $posterProducts = $products->map(function (Product $product) use ($poster_account, $cart) {
            $cartProduct = collect($cart['items'])->first(fn($item) => $item['id'] === (string) $product->id);

            $emojibar_bar_account = $product->poster_accounts->first(
                fn(PosterAccount $account) => $account->account_name === self::DEFAULT_POSTER_ACCOUNT_NAME
            );

            $product_poster_account = $product->poster_accounts->first(
                fn(PosterAccount $account) => $account->id === $poster_account->id,
                $emojibar_bar_account // default poster account
            );

            // todo: what if variant is ordered
            // isset($cartProduct['variant_id'])

            return [
                'count' => $cartProduct['quantity'],
                'product_id' => $product_poster_account->pivot->poster_id
            ];
        });

        // The paid cart lines, before sticks are added, for the Poster promotions.
        $promotionLines = $products->map(fn(Product $product, $key) => [
            'product' => $product,
            'quantity' => (int) $posterProducts[$key]['count'],
            'poster_id' => (int) $posterProducts[$key]['product_id'],
            // the same price $total is summed from, in kopecks
            'price' => (int) $product->prices[0]->price,
        ])->values()->all();

        // no_cutlery suppresses sticks/training_sticks entirely — no cutlery-related
        // poster line items, and their info is overwritten in the comment/receipt below
        $noCutlery = !empty($data['no_cutlery']);

        if (!$noCutlery && intval($data['sticks']) > 0) {
            $posterSticks = $posterProducts->first(function ($posterProduct) {
                return $posterProduct['product_id'] === $this->getSticksPosterId();
            });

            if ($posterSticks) {
                $posterProducts = $posterProducts->filter(function ($posterProduct) {
                    return $posterProduct['product_id'] !== $this->getSticksPosterId();
                });
            }

            $posterProducts->add([
                'name' => 'Палички для суші',
                'product_id' => $this->getSticksPosterId(),
                // merge sticks count from checkout form and from the cart
                'count' => $data['sticks'] + ($posterSticks['count'] ?? 0)
            ]);
        }

        if (!$noCutlery && intval($data['training_sticks'] ?? 0) > 0) {
            $posterTrainingSticks = $posterProducts->first(function ($posterProduct) {
                return $posterProduct['product_id'] === $this->getTrainingSticksPosterId();
            });

            if ($posterTrainingSticks) {
                $posterProducts = $posterProducts->filter(function ($posterProduct) {
                    return $posterProduct['product_id'] !== $this->getTrainingSticksPosterId();
                });
            }

            $posterProducts->add([
                'name' => 'Затискач для паличок',
                'product_id' => $this->getTrainingSticksPosterId(),
                // merge training sticks count from checkout form and from the cart
                'count' => $data['training_sticks'] + ($posterTrainingSticks['count'] ?? 0)
            ]);
        }

        PosterApi::init([
            'account_name' => $poster_account->account_name,
            'application_id' => $poster_account->application_id,
            'application_secrete' => $poster_account->application_secret,
            'access_token' => $poster_account->access_token,
        ]);

        // no_cutlery overwrites persons/sticks info with a single "no cutlery" message
        $cutleryComments = $noCutlery
            ? [['', trans('layerok.restapi::lang.receipt.no_cutlery')]]
            : [
                [trans('layerok.restapi::lang.receipt.persons_amount'), $data['sticks']],
                [trans('layerok.restapi::lang.receipt.training_sticks_amount'), $data['training_sticks'] ?? null],
            ];

        // The register reads the bonus amount off the end of this comment, so the
        // client's own text must not be able to contain that marker — otherwise a
        // customer could type it in and grant themselves a discount.
        $bonusLabel = trans('layerok.restapi::lang.receipt.bonuses_used');
        $clientComment = preg_replace(
            '/' . preg_quote($bonusLabel, '/') . '\s*:?\s*[\d.,]*\s*₴?/ui',
            '',
            (string) ($data['comment'] ?? '')
        );

        $posterComment = collect(array_merge([
            ['', trim($clientComment)],
            [trans('layerok.restapi::lang.receipt.change'), $data['change']],
            [trans('layerok.restapi::lang.receipt.payment_method'), $paymentMethod->name],
        ], $cutleryComments))
            ->filter(fn($part) => !empty($part[1]))
            ->map(fn($part) => ($part[0] ? $part[0] . ': ' : '') . $part[1])
            ->join(' || ');

        // todo: write a test for calculation of cart total
        $total = $products->reduce(function ($acc, $product) use ($cart) {
            $item = collect($cart['items'])->first(fn($item) => $item['id'] === (string) $product->id);
            return $acc + $product->prices[0]->price * $item['quantity'];
        }, 0);

        if ($takeawayError = $this->takeawayMinimumError($shippingMethod, $spot, (int) $total)) {
            return $takeawayError;
        }

        $incomingOrder = [
            'spot_id' => $spot->tablet->tablet_id,
            'phone' => $data['phone'],
            'comment' => $posterComment,
            'products' => $posterProducts,
            'first_name' => $data['firstname'] ?? null,
            'last_name' => $data['lastname'] ?? null,
            'service_mode' => $mode,
            'address' => $address,
        ];

        if ($clientAddress) {
            $incomingOrder['client_address'] = $clientAddress;
        }

        // Gifts are free, so they stay out of $total. A discount promotion lowers
        // what the client pays ($payable): the bonus limit, the WayForPay charge and
        // the receipt use that. The area minimum and the free delivery threshold
        // stay on the full $total, as before.
        $orderType = $shippingMethod->code === ShippingMethodCode::COURIER
            ? PosterPromotion::ORDER_TYPES_COURIER
            : PosterPromotion::ORDER_TYPES_TAKEAWAY;
        // When both a gift and a discount apply, the client (or the call centre)
        // picks one; without a choice — e.g. an older app — the gift wins.
        // "none" takes no promotion at all, so that bonus points can be spent
        // instead (points and promotions do not combine, see below).
        $promotionChoice = $data['promotion_choice'] ?? null;
        $appliedPromotions = $promotionChoice === 'none'
            ? []
            : $this->applyPosterPromotions($poster_account, $spot, $promotionLines, $orderType, $promotionChoice === 'discount');

        if ($appliedPromotions === null) {
            $appliedPromotions = [];
        } else {
            $this->assertExpectedPromotions($data['expected_promotions'] ?? [], $appliedPromotions);
        }

        if ($appliedPromotions) {
            $incomingOrder['promotion'] = array_column($appliedPromotions, 'poster');
        }

        $promotionDiscount = PosterPromotionService::discountTotal($appliedPromotions);
        $payable = $total - $promotionDiscount;

        $delivery_time += $this->extraWaitMinutes($spot, $products);

        $overriddenTime = false;
        $deliveryAt = $this->resolveDeliveryTime($user, $data, $delivery_time, $overriddenTime);
        $incomingOrder['delivery_time'] = $deliveryAt->format('Y-m-d H:i:s');
        $incomingOrder['delivery_minutes'] = $overriddenTime ? null : $delivery_time;

        // A copy of the promised time in the comment, so it is printed and visible
        // wherever Poster's own delivery time field is not. It goes in before the
        // bonus marker, which the register expects at the very end.
        $incomingOrder['comment'] = collect([
            $incomingOrder['comment'],
            trans($shippingMethod->code === ShippingMethodCode::COURIER
                ? 'layerok.restapi::lang.receipt.deliver_at'
                : 'layerok.restapi::lang.receipt.ready_at'
            ) . ': ' . self::formatDeliveryAt($deliveryAt),
            // So the gift and the discount are seen on the order even where Poster
            // does not show the promotion. Before the bonus marker, which must stay last.
            self::formatGifts($appliedPromotions),
            self::formatDiscounts($appliedPromotions),
        ])->filter()->join(' || ');

        $data['delivery_at'] = $deliveryAt;
        $data['callcenter_delivery_at'] = $overriddenTime ? $deliveryAt : null;
        $data['spot_minutes'] = $delivery_time;
        $courier_fee = null;
        if ($shippingMethod->code === ShippingMethodCode::COURIER && $isAddressSystem) {
            try {
                if ($user) {
                    $user->fill([
                        'house_type' => $data['house_type'] ?? null,
                        'house'     => $data['house'] ?? null,
                        'floor'    => $data['floor'] ?? null,
                        'apartment' => $data['apartment'] ?? null,
                        'entrance'      => $data['entrance'] ?? null,
                        'street' => $address_id ?? null,
                    ]);
                    $user->save();
                }
            } catch (\Exception $e) {
            }

            $data['spot_minutes'] = null;
            $data['delivery_minutes'] = $delivery_time;
            if ($total / 100 < $area->min) {
                return response()->json(['message' => 'Error', 'errors' => ['area_min' => ["Area min is $area->min"]]], 400);
            }
            if ($total / 100 < $area->min_amount) {
                $courier_fee = $area->delivery_price;
                $data['delivery_price_uah'] = $courier_fee . " ₴";
                $incomingOrder['delivery_price'] = $courier_fee * 100;
            } else {
                $data['delivery_price_uah'] = 0 . " ₴";
                $incomingOrder['delivery_price'] = 0;
            }
        }

        if ($shippingMethod->code === ShippingMethodCode::TAKEAWAY) {
            $incomingOrder['service_mode'] = ServiceMode::TAKEAWAY;
        }

        $usedBonus = 0;
        $bonusUser = $user;
        $bonusClientId = null;

        if ($user) {
            $bonusService = new BonusService();

            // A call centre operator orders for someone else, so the points come
            // from the phone on the order rather than the operator's account.
            $bonusPhone = $bonusService->subjectPhone($user, $data);
            $bonusUser = $bonusService->findUserByPhone($bonusPhone) ?? $user;

            if (isset($data['bonuses_to_use'])) {
                if (!$bonusService->enabledForRequest($data)) {
                    return response()->json(['message' => 'Error', 'errors' => ['bonusesToUse' => ['Bonuses are disabled']]], 400);
                }
                $usedBonus = (int) $data['bonuses_to_use'];
                // Poster only writes whole currency units, so points are spent in
                // whole hryvnia. Anything finer is floored rather than rejected.
                $usedBonus = intdiv($usedBonus, 100) * 100;
            }

            if ($usedBonus > 0) {
                // Points do not combine with any Poster promotion: neither with a
                // discount (10% off takeaway) nor with a gift (2+1 pizza).
                if ($appliedPromotions) {
                    return response()->json(['message' => 'Error', 'errors' => ['bonusesToUse' => [
                        trans('layerok.restapi::validation.bonus_with_promotion', [
                            'name' => trim((string) $appliedPromotions[0]['name']),
                        ]),
                    ]]], 400);
                }

                // A courier order spends points only once it reaches free delivery:
                // below the threshold the client would pay for delivery after all.
                // Said in the error itself, so older app versions show the reason.
                $freeDeliveryFrom = $this->freeDeliveryThreshold($shippingMethod, $area);

                if ($freeDeliveryFrom > 0 && $total < $freeDeliveryFrom) {
                    return response()->json(['message' => 'Error', 'errors' => ['bonusesToUse' => [
                        trans('layerok.restapi::validation.bonus_free_delivery', [
                            'min' => intdiv($freeDeliveryFrom, 100),
                            'missing' => (int) ceil(($freeDeliveryFrom - $total) / 100),
                        ]),
                    ]]], 400);
                }

                $bonusClientId = $bonusService->findClientId($bonusPhone);

                if ($usedBonus > $bonusService->posterBalance($bonusClientId)) {
                    return response()->json('Not enough bonuses', 400);
                }

                // Excluded categories do not count towards the limit, so an order of
                // one eligible item at 100 and one excluded item at 100 allows 20 of 100.
                $max = (int) Settings::get('max_bonus');
                $limit = $bonusService->maxSpendable($bonusService->eligibleTotal($products, $cart));

                if ($usedBonus > $limit) {
                    return response()->json(['message' => 'Error', 'errors' => ['bonusesToUse' => [trans("layerok.restapi::validation.bonus_limit", ['max' => $max])]]], 400);
                }

                // The client always pays at least the area's minimum order for a
                // courier (with a minimum of 200 an order of 205 takes 5 points),
                // and no less than the free delivery threshold when the order got
                // free delivery.
                $minPayment = $this->minimumPayment($shippingMethod, $area, (int) $total);
                $payableLimit = intdiv(max(0, $payable - $minPayment), 100) * 100;

                if ($usedBonus > $payableLimit) {
                    return response()->json(['message' => 'Error', 'errors' => ['bonusesToUse' => [
                        $minPayment > 0
                            ? trans('layerok.restapi::validation.bonus_min_payment', [
                                'max' => intdiv($payableLimit, 100),
                                'min' => intdiv($minPayment, 100),
                            ])
                            : trans('layerok.restapi::validation.bonus_over_total', ['max' => intdiv($payableLimit, 100)]),
                    ]]], 400);
                }
            }
        }

        // The comment is composed before the bonuses are validated, so the note is
        // appended here — in time for both the prepaid order stored for WayForPay
        // and the order sent straight to Poster.
        if ($usedBonus > 0) {
            $incomingOrder['comment'] = collect([
                $incomingOrder['comment'] ?? null,
                trans('layerok.restapi::lang.receipt.bonuses_used') . ': ' . intdiv($usedBonus, 100) . ' ₴',
            ])->filter()->join(' || ');
        }
        $stock = new SpotStockService();

        if ($paymentMethod->code === 'wayforpay') {
            $merchantAccount = $spot->merchant_account ?? null;
            $merchantSecretKey = $spot->merchant_secret_key ?? null;
            $domainName = $spot->domain_name ?? null;

            // Checked before anything is taken: failing after the points and stock
            // are reserved would leave them held by an order that can never be paid.
            if (!$merchantAccount || !$merchantSecretKey) {
                throw new \Exception("WayForPay credentials missing for this spot");
            }

            $incomingOrderTest = $incomingOrder;
            $incomingOrderTest['products'] = null;
            unset($incomingOrderTest['promotion']);
            $posterTest = (object) PosterApi::incomingOrders()
                ->createIncomingOrder($incomingOrderTest);
            if (isset($posterTest->error)) {
                $key = 'layerok.restapi::lang.poster.errors.' . $posterTest->error;
                if (\Lang::has($key)) {
                    $err_text = trans(
                        'layerok.restapi::lang.poster.errors.' . $posterTest->error
                    );
                } else {
                    $err_text =
                        $posterTest->message;
                }
                if ($err_text !== 'products is empty') {
                    throw new ValidationException([
                        $posterTest->error => $err_text
                    ]);
                }
            }

            // Held while the client pays; a declined or expired payment puts it back.
            $reservations = $stock->reserveOrFail($spot->id, $stock->quantitiesFromCart($cart));

            try {
                // The discounted total: it is what Poster's bill comes to, and it is
                // reported back to Poster as paid once the payment arrives.
                $order = $this->createOnlineOrder($incomingOrder, $payable, $cart, $spot->id, $deliveryAt, $overriddenTime, $appliedPromotions);
            } catch (\Throwable $e) {
                $stock->release($reservations);

                throw $e;
            }

            $stock->link($reservations, ['online_order_id' => $order->id]);
            $order_id = $order->id;
            $wayforpay_id = $order_id . '-' . time();
            $order->online_payment_id = $wayforpay_id;
            $order->save();

            // Points leave the Poster balance now, at placement, so they cannot be
            // spent again while the payment is in flight. A declined or expired
            // payment gives them back from the WayForPay service-url handler.
            if ($user && $usedBonus > 0) {
                $service = new BonusService();
                $row = $service->reserve($bonusUser, $usedBonus, (int) $order->id, null, $bonusClientId, (bool) $appliedPromotions);

                // If Poster did not actually take the points, do not discount the
                // charge — the client would pay less and keep the points.
                if (!$service->applyRow($row)) {
                    $usedBonus = 0;
                }
            }

            $client = new Client(
                optional($data)['first_name'],
                optional($data)['last_name'],
                optional($data)['email'],
                optional($data)['phone']
            );

            // Prepaid orders are charged the discounted amount. Poster is told the
            // full total was prepaid (see WayForPayController::sendPosterOrder), so
            // the bill arrives fully paid with the points folded into the payment.
            $way_total = ($payable - $usedBonus) / 100;

            $credential = new AccountSecretCredential($merchantAccount, $merchantSecretKey);
            $products = [
                new WayForPayProduct(
                    'Замовлення: #' . $order_id,
                    $way_total,
                    1
                )
            ];
            if ($courier_fee != null) {
                $products[] = new WayForPayProduct(
                    'Курьер',
                    $courier_fee,
                    1
                );
            }
            if (isset($data['mobile']) && $data['mobile']) {

                $productNames = ["Замовлення: #$order_id"];
                $productPrices = [$way_total];
                $productCounts = [1];

                if ($courier_fee != null && $courier_fee > 0) {
                    $productNames[] = "Доставка";
                    $productPrices[] = $courier_fee;
                    $productCounts[] = 1;
                }

                $orderDate = time();
                $fields = [
                    $merchantAccount,
                    $domainName,
                    $wayforpay_id,
                    $orderDate,
                    $way_total + $courier_fee,
                    WayforpaySettings::get('currency'),
                    $productNames,
                    $productCounts,
                    $productPrices,
                ];
                $merchantSignature = SignatureHelper::calculateSignature(
                    $fields,
                    $merchantSecretKey
                );
                $data = [
                    "merchantAccount" => $merchantAccount,
                    "merchantDomainName" => $domainName,
                    "merchantSignature" => $merchantSignature,
                    "orderReference" => $wayforpay_id,
                    "orderDate" => $orderDate,
                    "amount" => $way_total + $courier_fee,
                    "currency" => WayforpaySettings::get('currency'),
                    "productName" => $productNames,
                    "productPrice" => $productPrices,
                    "productCount" => $productCounts,
                    "clientPhone" => $data['phone'] ?? null,
                    "clientEmail" => $data['email'] ?? null,
                    "clientFirstName" => $data['first_name'] ?? null,
                    "clientLastName" => $data['last_name'] ?? null,
                    "returnUrl" => WayforpaySettings::get('return_url') . "?order_id=$wayforpay_id&wait_time=$delivery_time&mobile=true",
                    "serviceUrl" => WayforpaySettings::get('service_url') . "?spot_id=$spot->id",
                    "language" => WayforpaySettings::get('language'),
                    "orderLifetime" => 600,
                    "orderTimeout" => 600,
                ];

                $response = Http::asForm()->post(
                    "https://secure.wayforpay.com/pay?behavior=offline",
                    $data
                );

                return response()->json([
                    'success' => true,
                    'res' => $response->json(),
                    'poster_order' => $order_id,
                    'wayforpay_order' => $wayforpay_id
                ]);
            }
            $form = PurchaseWizard::get($credential)
                ->setOrderReference($wayforpay_id)
                ->setAmount($way_total + $courier_fee)
                ->setCurrency(WayforpaySettings::get('currency'))
                ->setOrderDate(new \DateTime())
                ->setMerchantDomainName($domainName)
                ->setClient($client)
                ->setProducts(new ProductCollection($products))
                ->setReturnUrl(WayforpaySettings::get('return_url') . "?order_id=$order_id&wait_time=$delivery_time")
                ->setServiceUrl(WayforpaySettings::get('service_url') . "?spot_id=$spot->id")
                ->setLanguage(WayforpaySettings::get('language'))
                ->setOrderLifetime(600)
                ->setOrderTimeout(600)
                ->getForm()
                ->getAsString();
            // $form = WayForPay::purchase(
            //     $wayforpay_id,
            //     // $poster_order_id,
            //     $way_total,
            //     $client,
            //     // $way_products,
            //     new ProductCollection([
            //         new WayForPayProduct(
            //             'Замовлення: #' . $order_id,
            //             $way_total,
            //             1
            //         ),
            //     ]),
            //     WayforpaySettings::get('currency'),
            //     null,
            //     WayforpaySettings::get('language'),
            //     null,
            //     $spot->city->thankyou_page_url . "?order_id=$order_id",
            //     WayforpaySettings::get('service_url') . "?spot_id=$spot->id",
            //     null,
            //     null,
            //     null,
            //     60,
            //     120,

            // )->getAsString(); // Get html form as string

            // $cart->delete();
            return response()->json([
                'success' => true,
                'form' => $form,
                'poster_order' => $order_id
            ]);
        }
        $reservations = $stock->reserveOrFail($spot->id, $stock->quantitiesFromCart($cart));

        // todo: create DTO for the poster order
        try {
            $posterResult = (object) PosterApi::incomingOrders()
                ->createIncomingOrder($incomingOrder);
        } catch (\Throwable $e) {
            $stock->release($reservations);

            throw $e;
        }

        if (isset($posterResult->error)) {
            $stock->release($reservations);

            $key = 'layerok.restapi::lang.poster.errors.' . $posterResult->error;
            if (\Lang::has($key)) {
                $err_text = trans(
                    'layerok.restapi::lang.poster.errors.' . $posterResult->error
                );
            } else {
                $err_text =
                    $posterResult->message;
            }

            throw new ValidationException([
                $posterResult->error => $err_text
            ]);
        }

        if (!isset($posterResult->response)) {
            // probably poster pos services are down
            // Stock stays taken: the order still reaches the spot, through Telegram.
            $api = new Api($spot->bot->token);

            try {
                $api->sendMessage([
                    'text' => $this->generateReceipt(
                        trans("layerok.restapi::lang.receipt.order_sending_error"),
                        $cart,
                        $shippingMethod,
                        $paymentMethod,
                        $data,
                        $spot,
                        $usedBonus,
                        $appliedPromotions
                    ),
                    'parse_mode' => "html",
                    'chat_id' => $spot->chat->internal_id
                ]);
            } catch (\Throwable $exception) {
                try {
                    \Log::error($exception->getMessage());
                } catch (\Exception $exception) {
                }
            }

            // todo: validate version
            $userWebClientVersion = request()->header('x-web-client-version');

            if (!$userWebClientVersion) {
                throw new \ValidationException([
                    trans('layerok.restapi::validation.send_order_error')
                ]);
            }

            if (Comparator::compare($userWebClientVersion, '<', '2024.2.11')) {
                throw new \ValidationException([
                    trans('layerok.restapi::validation.send_order_error')
                ]);
            }

            return response()->json([
                'success' => true,
            ]);
        }


        $poster_order_id = $posterResult->response->incoming_order_id + $add_to_poster_id;

        // So a cancellation in Poster can put the stock back.
        $stock->link($reservations, ['incoming_order_id' => (int) $poster_order_id]);

        if ($user) {
            $usedBonus = (int) ($data['bonuses_to_use'] ?? 0);

            // Points are written off in Poster right away, so the balance is correct
            // everywhere — including the register — before the client can order again.
            // A rejected order gives them back via the Poster webhook.
            if ($usedBonus > 0) {
                (new BonusService())->apply($bonusUser, $usedBonus, (int) $poster_order_id, $bonusClientId, (bool) $appliedPromotions);
            }
        }

        $api = new Api($spot->bot->token);
        $telegramRes = null;
        try {
            // В 1 хвилину 1 бот може надіслати не більше 20 повідомлень.
            $telegramRes = $api->sendMessage([
                'text' => $this->generateReceipt(
                    trans('layerok.restapi::lang.receipt.new_order') . ' #' . $poster_order_id,
                    $cart,
                    $shippingMethod,
                    $paymentMethod,
                    $data,
                    $spot,
                    $usedBonus,
                    $appliedPromotions
                ),
                'parse_mode' => "html",
                'chat_id' => $spot->chat->internal_id
            ]);
        } catch (\Exception $exception) {
            try {
                \Log::error($exception->getMessage());
            } catch (\Exception $exception) {
            }
        }
        return response()->json([
            'success' => true,
            'poster_order' => $posterResult->response
        ]);
    }

    public function validate($data)
    {
        $rules = [
            'phone' => 'required|phoneUa',
            'firstname' => 'min:2|nullable',
            'lastname' => 'min:2|nullable',
            'email' => 'email|nullable',
            'shipping_method_id' => 'exists:offline_mall_shipping_methods,id',
            'payment_method_id' => 'exists:offline_mall_payment_methods,id',
            'spot_id' => 'exists:layerok_posterpos_spots,id',
            'delivery_time' => 'nullable|date'
        ];

        if (isset($data['shipping_method_id'])) {
            $shippingMethod = ShippingMethod::where('id', $data['shipping_method_id'])->first();
            if ($shippingMethod) {
                if ($shippingMethod->code === 'courier') {
                    $rules['address'] = 'required';
                    $messages['address.required'] = trans('layerok.restapi::validation.address_required');
                }
            }
        }

        $messages = [
            'email.required' => trans('offline.mall::lang.components.signup.errors.email.required'),
            'email.email' => trans('offline.mall::lang.components.signup.errors.email.email'),
            'phone.phone_ua' => trans('layerok.posterpos::lang.validation.phone.ua'),
            'email.non_existing_user' => trans('layerok.restapi::validation.customer_exists'),
            'shipping_method_id' => trans('layerok.restapi::validation.shipping_method_exists'),
            'payment_method_id' => trans('layerok.restapi::validation.payment_method_exists'),
            'firstname.min' => trans('layerok.restapi::validation.firstname_min'),
            'lastname.min' => trans('layerok.restapi::validation.lastname_min'),
            'spot_id' => trans('layerok.restapi::validation.spot_exists'),
        ];

        $validation = Validator::make($data, $rules, $messages);

        if ($validation->fails()) {
            throw new ValidationException($validation);
        }
    }

    public static function generateReceipt(
        string $headline,
        $cart,
        ShippingMethod $shippingMethod,
        PaymentMethod $paymentMethod,
        $data,
        ?Spot $spot = null,
        int $usedBonus = 0,
        array $appliedPromotions = []
    ): string {
        $money = app()->make(Money::class);
        $receipt = new Receipt();

        $products = Product::with([
            'poster_accounts'
        ])->whereIn('id', collect($cart['items'])->map(fn($item) => $item['id']))->get();


        $receiptProducts = $products->map(function (Product $product) use ($cart) {
            $cartProduct = collect($cart['items'])->first(fn($item) => $item['id'] === (string) $product->id);

            return [
                'name' => $product['name'],
                'count' => $cartProduct['quantity']
            ];
        });

        // todo: write a test for calculation of cart total
        $total = $products->reduce(function ($acc, $product) use ($cart) {
            $item = collect($cart['items'])->first(fn($item) => $item['id'] === (string) $product->id);
            return $acc + $product->prices[0]->price * $item['quantity'];
        }, 0);

        $phone_formatted = $data['phone'];
        if (str_starts_with($phone_formatted, '+38')) {
            $phone_formatted = substr($phone_formatted, 3);
        }

        $noCutlery = !empty($data['no_cutlery']);

        // no_cutlery overwrites persons/sticks info with a single "no cutlery" message
        $personsAmount = $noCutlery ? null : ($data['sticks'] ?? null);
        $trainingSticksAmount = $noCutlery ? null : ($data['training_sticks'] ?? null);
        $cutleryMessage = $noCutlery ? trans('layerok.restapi::lang.receipt.no_cutlery') : null;

        // Only set when an operator picked the time. It supersedes the estimate, so
        // the minutes are left out whenever there is one.
        $deliveryAt = self::formatDeliveryAt($data['callcenter_delivery_at'] ?? null);

        $receipt
            ->headline(htmlspecialchars($headline))
            ->field(
                trans('layerok.restapi::lang.receipt.spot'),
                htmlspecialchars($spot->name ?? null)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.first_name'),
                htmlspecialchars($data['firstname'] ?? null)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.last_name'),
                htmlspecialchars($data['lastname'] ?? null)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.phone'),
                htmlspecialchars($phone_formatted)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.delivery_method'),
                htmlspecialchars($shippingMethod->name)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.address'),
                htmlspecialchars($data['address'] ?? '')
            )
            ->field(
                trans('layerok.restapi::lang.receipt.payment_method'),
                htmlspecialchars($paymentMethod->name)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.change'),
                htmlspecialchars($data['change'] ?? null)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.persons_amount'),
                htmlspecialchars($personsAmount ?? '')
            )
            ->field(
                trans('layerok.restapi::lang.receipt.training_sticks_amount'),
                htmlspecialchars($trainingSticksAmount ?? '')
            )
            ->field(
                trans('layerok.restapi::lang.receipt.cutlery'),
                htmlspecialchars($cutleryMessage ?? '')
            )
            ->field(
                trans('layerok.restapi::lang.receipt.comment'),
                htmlspecialchars($data['comment'] ?? null)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.delivery_price'),
                htmlspecialchars($data['delivery_price_uah'] ?? null)
            )
            ->field(
                trans('layerok.restapi::lang.receipt.callcenter_delivery_at'),
                htmlspecialchars($deliveryAt ?? '')
            )
            ->field(
                trans('layerok.restapi::lang.receipt.delivery_minutes'),
                htmlspecialchars($deliveryAt ? '' : (self::formatMinutes($data['delivery_minutes'] ?? null) ?? ''))
            )
            ->field(
                trans('layerok.restapi::lang.receipt.spot_minutes'),
                htmlspecialchars($deliveryAt ? '' : (self::formatMinutes($data['spot_minutes'] ?? null) ?? ''))
            )
            ->newLine()
            ->b(trans('layerok.restapi::lang.receipt.order_items'))
            ->colon()
            ->newLine()
            ->map($receiptProducts, function ($item) {
                $this->product(
                    htmlspecialchars($item['name']),
                    htmlspecialchars($item['count'])
                )->newLine();
            });

        $gifts = PosterPromotionService::gifts($appliedPromotions);
        $discount = PosterPromotionService::discountTotal($appliedPromotions);

        if ($gifts) {
            $receipt
                ->newLine()
                ->b(trans('layerok.restapi::lang.receipt.gifts'))
                ->colon()
                ->newLine()
                ->map($gifts, function ($applied) {
                    $this->product(
                        htmlspecialchars($applied['gift_name'] . ' (' . $applied['name'] . ')'),
                        htmlspecialchars((string) $applied['gift_count'])
                    )->newLine();
                });
        }

        $receipt->newLine();

        foreach (PosterPromotionService::discounts($appliedPromotions) as $applied) {
            $receipt->field(
                htmlspecialchars(trans('layerok.restapi::lang.receipt.promotion_discount', [
                    'name' => $applied['name'],
                    'percent' => $applied['percent'],
                ])),
                '−' . self::formatReceiptMoney($money, (int) $applied['discount'])
            );
        }

        $receipt
            ->field(
                trans('layerok.restapi::lang.receipt.bonuses_used'),
                $usedBonus > 0 ? self::formatReceiptMoney($money, $usedBonus) : null
            )
            ->field(
                trans('layerok.restapi::lang.receipt.total'),
                self::formatReceiptMoney($money, $total - $discount - $usedBonus)
            );

        return $receipt->getText();
    }
    /**
     * No timezone conversion on purpose: both the DateTime built at checkout and
     * the stored column already hold the account-local time that was promised.
     */
    public static function formatDeliveryAt($value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d.m.Y H:i');
        }

        $value = trim((string) $value);
        $time = $value === '' ? false : strtotime($value);

        return $time === false ? null : date('d.m.Y H:i', $time);
    }

    /**
     * Kopecks as the receipt shows money. The shop's formatter rounds to whole
     * hryvnias, which loses the kopecks a percentage discount leaves, so those are
     * written out: 102100 -> "1,021 ₴", 102120 -> "1,021.20 ₴".
     */
    private static function formatReceiptMoney(Money $money, int $kopecks): string
    {
        if ($kopecks % 100 === 0) {
            return $money->format($kopecks, null, Currency::$defaultCurrency);
        }

        return number_format($kopecks / 100, 2, '.', ',') . ' ₴';
    }

    /**
     * "Подарунки за акцією: Піца Спешл × 1" for the Poster comment, null without gifts.
     */
    public static function formatGifts(array $appliedPromotions): ?string
    {
        $gifts = PosterPromotionService::gifts($appliedPromotions);

        if (!$gifts) {
            return null;
        }

        return trans('layerok.restapi::lang.receipt.gifts') . ': ' . collect($gifts)
            ->map(fn($applied) => $applied['gift_name'] . ' × ' . $applied['gift_count'])
            ->join(', ');
    }

    /**
     * "Знижка за акцією «Скидка самовывоз 10%» (10%): −35 ₴" for the Poster
     * comment, so the cashier can check the bill; null without a discount.
     */
    public static function formatDiscounts(array $appliedPromotions): ?string
    {
        $discounts = PosterPromotionService::discounts($appliedPromotions);

        if (!$discounts) {
            return null;
        }

        return collect($discounts)
            ->map(fn($applied) => trans('layerok.restapi::lang.receipt.promotion_discount', [
                'name' => $applied['name'],
                'percent' => $applied['percent'],
            ]) . ': −' . rtrim(rtrim(number_format($applied['discount'] / 100, 2, '.', ''), '0'), '.') . ' ₴')
            ->join(', ');
    }

    /**
     * The refusal for a takeaway order below the minimum set in the backend
     * (0: no minimum), or null. Measured on the goods before promotions and
     * points, like the area's minimum for a courier.
     *
     * Released app versions show an error only next to its field, so it is sent
     * under the spot field, or the phone one where the city has a single spot and
     * the spot field is hidden. The site shows it above the order button.
     */
    private function takeawayMinimumError(ShippingMethod $shippingMethod, Spot $spot, int $total): ?JsonResponse
    {
        $min = (int) OrderSettings::get('takeaway_min_sum', 0) * 100;

        if ($shippingMethod->code !== ShippingMethodCode::TAKEAWAY || $min <= 0 || $total >= $min) {
            return null;
        }

        $spotFieldShown = Spot::where('city_id', $spot->city_id)->where('published', 1)->count() > 1;

        return response()->json(['message' => 'Error', 'errors' => [
            $spotFieldShown ? 'spotId' : 'phone' => [
                trans('layerok.restapi::validation.takeaway_min', [
                    'min' => intdiv($min, 100),
                    'missing' => (int) ceil(($min - $total) / 100),
                ]),
            ],
        ]], 400);
    }

    /**
     * The order sum (kopecks) a courier order gets free delivery from, 0 for
     * takeaway or an area without a threshold.
     */
    private function freeDeliveryThreshold(ShippingMethod $shippingMethod, $area): int
    {
        if ($shippingMethod->code !== ShippingMethodCode::COURIER || !$area) {
            return 0;
        }

        return max(0, (int) round(((float) $area->min_amount) * 100));
    }

    /**
     * The least a client pays (kopecks) after points, nothing for takeaway. For a
     * courier: the area's minimum order, and if the order reached the free delivery
     * threshold (min_amount), that threshold too — otherwise points pull the paid
     * sum under it and the register charges delivery after all (customer
     * complaints, Dec 2026). Free delivery is decided on the full $total, as above.
     */
    private function minimumPayment(ShippingMethod $shippingMethod, $area, int $total): int
    {
        if ($shippingMethod->code !== ShippingMethodCode::COURIER || !$area) {
            return 0;
        }

        $minOrder = (int) round(((float) $area->min) * 100);
        $freeDeliveryFrom = (int) round(((float) $area->min_amount) * 100);

        if ($freeDeliveryFrom > 0 && $total >= $freeDeliveryFrom) {
            return max(0, $minOrder, $freeDeliveryFrom);
        }

        return max(0, $minOrder);
    }

    /**
     * Never lets a promotion problem stop the order: without it the client simply
     * gets no gift, which the operator can still add on the register. Null when
     * the promotions could not be worked out at all.
     */
    private function applyPosterPromotions(PosterAccount $account, Spot $spot, array $lines, string $orderType, bool $preferDiscount = false): ?array
    {
        try {
            return (new PosterPromotionService())->applyToOrder($account, $spot, $lines, $orderType, $preferDiscount);
        } catch (\Throwable $e) {
            \Log::error('Poster promotions were not applied: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * The client sends the promotions whose gifts it showed. When one of them does
     * not apply any more — most often its time window closed while the client was
     * at checkout — the order is refused rather than quietly placed without the
     * gift. The client then reloads the promotions and the gift disappears.
     *
     * Checked once, at placement: a WayForPay order keeps its gift when the payment
     * arrives after the window has closed.
     */
    private function assertExpectedPromotions($expected, array $applied): void
    {
        $expected = collect(is_array($expected) ? $expected : [])
            ->map(fn($id) => (int) $id)
            ->filter()
            ->unique();
        $missing = $expected->diff(array_column($applied, 'promotion_id'));

        if ($missing->isEmpty()) {
            return;
        }

        $promotion = PosterPromotion::find($missing->first());
        $name = $promotion ? $promotion->name : '';

        throw new ValidationException([
            'promotion_unavailable' => $promotion && $promotion->hasSchedule()
                ? trans('layerok.restapi::validation.promotion_window', [
                    'name' => $name,
                    'schedule' => self::formatPromotionSchedule($promotion),
                ])
                : trans('layerok.restapi::validation.promotion_unavailable', ['name' => $name]),
        ]);
    }

    /**
     * "у пн, ср, пт з 11:00 до 22:00", "з 11:00 до 22:00", "у сб, нд" — in the
     * client's language.
     */
    private static function formatPromotionSchedule(PosterPromotion $promotion): string
    {
        $parts = [];
        $days = $promotion->activeDays();

        if ($days) {
            $names = trans('layerok.restapi::lang.promotion.weekdays');
            $parts[] = trans('layerok.restapi::lang.promotion.on_days', [
                'days' => implode(', ', array_map(fn($day) => $names[$day] ?? $day, $days)),
            ]);
        }

        if ($promotion->hasWindow()) {
            $parts[] = trans('layerok.restapi::lang.promotion.from_to', [
                'from' => $promotion->active_from,
                'to' => $promotion->active_to,
            ]);
        }

        return implode(' ', $parts);
    }

    public static function formatMinutes($minutes)
    {

        $hours = floor($minutes / 60);
        $mins = $minutes % 60;

        if ($minutes == 0) return null;

        $result = '';

        if ($hours > 0) {
            $result .= $hours . ' год';
        }

        if ($mins > 0) {
            $result .= ($hours ? ' ' : '') . $mins . ' хв';
        };
        return $result;
    }
    public function isDebugOn()
    {
        return !!request()->header('x-debug-mode');
    }

    public function getSticksPosterId()
    {
        return Config::get('layerok.restapi::order.sushi_sticks_poster_id');
    }

    /**
     * Minutes to add because the order contains something slow to make.
     *
     * Which categories count is configured on the wait time page, and each spot
     * decides whether it applies and by how much.
     */
    private function extraWaitMinutes(?Spot $spot, $products): int
    {
        if (!$spot || !$spot->extra_wait_enabled) {
            return 0;
        }

        $categories = PosterSettings::extraWaitCategories();

        if (!$categories) {
            return 0;
        }

        $matches = collect($products)->contains(
            fn($product) => $product->categories->pluck('id')->intersect($categories)->isNotEmpty()
        );

        return $matches ? max(0, (int) $spot->extra_wait_minutes) : 0;
    }

    public function getTrainingSticksPosterId()
    {
        return Config::get('layerok.restapi::order.training_sticks_poster_id');
    }

    private function resolveDeliveryTime($user, array $data, $waitMinutes, ?bool &$overridden = null): \DateTimeInterface
    {
        $overridden = false;

        // Poster reads this as account-local time. The server runs UTC, so a naive
        // timestamp lands hours in the past and is rejected as dateNotInTheFuture.
        $zone = new \DateTimeZone(Config::get('layerok.restapi::order.timezone'));
        $now = new \DateTime('now', $zone);
        $requested = trim((string) ($data['delivery_time'] ?? ''));

        if ($requested !== '' && $user && $user->isCallCenterAdmin()) {
            try {
                $chosen = new \DateTime($requested, $zone);

                if ($chosen > $now) {
                    $overridden = true;

                    return $chosen;
                }
            } catch (\Throwable $e) {
            }
        }

        $due = (clone $now)->modify('+' . max(0, (int) $waitMinutes) . ' minutes');

        return $due > $now ? $due : (clone $now)->modify('+1 minute');
    }

    /**
     * The same delivery address in the structured form Poster stores.
     *
     * createIncomingOrder has no `address` parameter — only `client_address` — so
     * this is what actually reaches the delivery record, and the coordinates are
     * what let the order appear on a map. They are the street's coordinates from
     * the picked Address record; house-level precision is not available.
     */
    private function buildClientAddress(Address $address, ?Spot $spot, array $data): array
    {
        $street = collect([
            $address->name_ua,
            $data['house'] ?? null,
        ])->filter(fn($part) => trim((string) $part) !== '')->join(', ');

        $details = collect([
            'Квартира' => $data['apartment'] ?? null,
            "Під'їзд" => $data['entrance'] ?? null,
            'Поверх' => $data['floor'] ?? null,
        ])->filter(fn($value) => trim((string) $value) !== '')
            ->map(fn($value, $label) => $label . ': ' . $value)
            ->join(', ');

        $place = collect([
            $spot ? optional($spot->city)->name : null,
            $address->suburb_ua,
        ])->filter(fn($part) => trim((string) $part) !== '')->join(', ');

        return array_filter([
            'address1' => $street,
            'address2' => $details,
            'comment' => $place,
            'lat' => $address->lat !== null ? (float) $address->lat : null,
            'lng' => $address->lon !== null ? (float) $address->lon : null,
        ], fn($value) => $value !== null && $value !== '');
    }

    /**
     * Composes the delivery address as a single line, e.g.
     * "вулиця Академіка Сахарова, 40/1, Одеса, Котовського, Квартира: 39, Під'їзд: 1, Поверх: 10"
     *
     * The street and suburb come from the picked Address record, the city from the
     * spot resolved by the delivery area, and the rest from the fields the client
     * already sends alongside the order. Empty values are dropped together with
     * their label so the line never contains a dangling "Квартира: ".
     */
    private function formatDeliveryAddress(Address $address, ?Spot $spot, array $data): string
    {
        $parts = [
            $address->name_ua,
            $data['house'] ?? null,
            $spot ? optional($spot->city)->name : null,
            $address->suburb_ua,
        ];

        $details = [
            'Квартира' => $data['apartment'] ?? null,
            "Під'їзд" => $data['entrance'] ?? null,
            'Поверх' => $data['floor'] ?? null,
        ];

        foreach ($details as $label => $value) {
            if (trim((string) $value) !== '') {
                $parts[] = $label . ': ' . $value;
            }
        }

        return collect($parts)
            ->filter(fn($part) => trim((string) $part) !== '')
            ->join(', ');
    }

    private function pointInPolygon($x, $y, $poly)
    {
        $c = false;
        $l = count($poly);

        for ($i = 0, $j = $l - 1; $i < $l; $j = $i++) {
            $xj = $poly[$j][0];
            $yj = $poly[$j][1];
            $xi = $poly[$i][0];
            $yi = $poly[$i][1];

            $where = ($yi - $yj) * ($x - $xi) - ($xi - $xj) * ($y - $yi);

            if ($yj < $yi) {
                if ($y >= $yj && $y < $yi) {
                    if ($where == 0)
                        return true; // point on the line
                    if ($where > 0) {
                        if ($y == $yj) {
                            // ray intersects vertex
                            $prevIndex = ($j == 0) ? $l - 1 : $j - 1;
                            if ($y > $poly[$prevIndex][1]) {
                                $c = !$c;
                            }
                        } else {
                            $c = !$c;
                        }
                    }
                }
            } elseif ($yi < $yj) {
                if ($y > $yi && $y <= $yj) {
                    if ($where == 0)
                        return true; // point on the line
                    if ($where < 0) {
                        if ($y == $yj) {
                            // ray intersects vertex
                            $prevIndex = ($j == 0) ? $l - 1 : $j - 1;
                            if ($y < $poly[$prevIndex][1]) {
                                $c = !$c;
                            }
                        } else {
                            $c = !$c;
                        }
                    }
                }
            } elseif ($y == $yi && (($x >= $xj && $x <= $xi) || ($x >= $xi && $x <= $xj))) {
                return true; // point on horizontal edge
            }
        }

        return $c;
    }
    private function createOnlineOrder($data, $total, $cart, $real_spot_id, $deliveryAt = null, $chosenByOperator = false, array $appliedPromotions = [])
    {
        $order = [
            'status'            => OnlineOrderStatus::WAITING,
            'online_payment_id' => $data['online_payment_id'] ?? null,
            'poster_id'         => null,
            'products'          => json_encode($data['products']),
            'phone'             => $data['phone'],
            'comment'           => $data['comment'],
            'first_name'        => $data['first_name'],
            'last_name'         => $data['last_name'],
            'address'           => $data['address'],
            'service_mode'      => $data['service_mode'],
            'spot_id'           => $data['spot_id'],
            'total'             => $total,
            'cart'              => json_encode($cart),
            'real_spot_id'      => $real_spot_id,
            'delivery_price'    => $data['delivery_price'],
            'delivery_minutes'  => $data['delivery_minutes'],
            // Passed in rather than read off $data: the Poster payload is $data here,
            // and neither time is one of its parameters.
            'delivery_at'       => $deliveryAt,
            'callcenter_delivery_at' => $chosenByOperator ? $deliveryAt : null,
            'client_address'    => isset($data['client_address']) ? json_encode($data['client_address']) : null,
        ];

        // With the gift names, so the receipt sent after payment can list them.
        // Only set when there are gifts, so orders keep working on a database where
        // the column has not been added yet.
        if ($appliedPromotions) {
            $order['promotion'] = json_encode($appliedPromotions);
        }

        // Create and return the order
        return OnlineOrder::create($order);
    }
}
