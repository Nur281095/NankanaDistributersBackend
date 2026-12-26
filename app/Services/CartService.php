<?php

namespace App\Services;

use App\Enums\PriceAudience;
use App\Exceptions\BusinessException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class CartService
{
    public const MAX_ITEM_QUANTITY = 999;

    public function __construct(
        private readonly CatalogService $catalogService,
    ) {}

    public function getOrCreateCart(User $user): Cart
    {
        return Cart::query()->firstOrCreate(['user_id' => $user->id]);
    }

    public function getCartForUser(User $user): Cart
    {
        $cart = $this->getOrCreateCart($user);

        return $this->loadCartRelations($cart);
    }

    /**
     * @param  array{product_id: int, quantity: int}  $data
     */
    public function addItem(User $user, array $data): Cart
    {
        $this->assertQuantityWithinLimit($data['quantity']);

        return DB::transaction(function () use ($user, $data): Cart {
            $product = $this->catalogService->findPurchasableProduct($data['product_id'], lockForUpdate: true, user: $user);
            $this->catalogService->assertStockAvailable($product, $data['quantity']);

            $cart = $this->getOrCreateCart($user);
            $price = $this->catalogService->salePrice($product, $user);

            $existingItem = $cart->items()
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if ($existingItem !== null) {
                $newQuantity = $existingItem->quantity + $data['quantity'];
                $this->assertQuantityWithinLimit($newQuantity);
                $this->catalogService->assertStockAvailable($product, $newQuantity);

                $existingItem->update([
                    'quantity' => $newQuantity,
                    'price' => $price,
                ]);
            } else {
                $cart->items()->create([
                    'product_id' => $product->id,
                    'quantity' => $data['quantity'],
                    'price' => $price,
                ]);
            }

            return $this->loadCartRelations($cart->fresh());
        });
    }

    public function updateItem(User $user, CartItem $cartItem, int $quantity): Cart
    {
        $this->assertCartItemOwnedByUser($user, $cartItem);
        $this->assertQuantityWithinLimit($quantity);

        return DB::transaction(function () use ($user, $cartItem, $quantity): Cart {
            $product = $this->catalogService->findPurchasableProduct($cartItem->product_id, lockForUpdate: true, user: $user);
            $this->catalogService->assertStockAvailable($product, $quantity);

            $cartItem->update([
                'quantity' => $quantity,
                'price' => $this->catalogService->salePrice($product, $user),
            ]);

            return $this->loadCartRelations($cartItem->cart->fresh());
        });
    }

    public function removeItem(User $user, CartItem $cartItem): Cart
    {
        $this->assertCartItemOwnedByUser($user, $cartItem);

        $cart = $cartItem->cart;
        $cartItem->delete();

        return $this->loadCartRelations($cart->fresh());
    }

    public function clearCart(User $user): Cart
    {
        $cart = $this->getOrCreateCart($user);
        $cart->items()->delete();

        return $this->loadCartRelations($cart->fresh());
    }

    /**
     * @return list<array{
     *     product_id: int,
     *     product_name: string,
     *     sku_code: string,
     *     unit: string|null,
     *     quantity: int,
     *     unit_price: string,
     *     line_total: string
     * }>
     */
    public function checkoutLinesFromCart(Cart $cart, ?User $user = null): array
    {
        $audience = $this->catalogService->audience($user);
        $cart = $this->loadCartRelations($cart);

        if ($cart->items->isEmpty()) {
            throw new BusinessException(
                'Your cart is empty.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $lines = [];

        foreach ($cart->items as $item) {
            $product = $this->catalogService->findPurchasableProduct($item->product_id, user: $user);
            $this->catalogService->assertStockAvailable($product, $item->quantity);

            $pricing = app(OfferPricingService::class)->price($product, $audience);
            $unitPrice = $pricing['unit_price'];

            $lines[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'sku_code' => $product->sku_code,
                'unit' => $product->unit,
                'quantity' => $item->quantity,
                'unit_price' => $unitPrice,
                'original_unit_price' => $pricing['regular_price'],
                'unit_savings' => $pricing['unit_savings'],
                'offer_id_snapshot' => $pricing['offer_id'],
                'offer_title_snapshot' => $pricing['offer_title'],
                'line_total' => bcmul($unitPrice, (string) $item->quantity, 2),
                'product' => $product,
            ];
        }

        return $lines;
    }

    public function clearItems(Cart $cart): void
    {
        $cart->items()->delete();
    }

    private function loadCartRelations(Cart $cart): Cart
    {
        return $this->withoutHiddenItems($cart->load([
            'items.product.brand',
            'items.product.company',
        ]));
    }

    /** Hidden items stay in the database but are left out of responses and checkout. */
    public function withoutHiddenItems(Cart $cart, ?User $user = null): Cart
    {
        $audience = $this->catalogService->audience($user);

        if ($audience === PriceAudience::Shop) {
            return $cart;
        }

        $cart->loadMissing('items.product');

        // A deleted product only has its stored price, which may be a shop price.
        return $cart->setRelation('items', $cart->items
            ->filter(fn (CartItem $item): bool => $item->product?->isVisibleTo($audience) === true)
            ->values());
    }

    private function assertCartItemOwnedByUser(User $user, CartItem $cartItem): void
    {
        $cartItem->loadMissing('cart');

        if ($cartItem->cart->user_id !== $user->id) {
            throw new BusinessException(
                'Cart item not found.',
                Response::HTTP_NOT_FOUND,
            );
        }
    }

    private function assertQuantityWithinLimit(int $quantity): void
    {
        if ($quantity < 1 || $quantity > self::MAX_ITEM_QUANTITY) {
            throw new BusinessException(
                'Cart item quantity must be between 1 and '.self::MAX_ITEM_QUANTITY.'.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }
}
