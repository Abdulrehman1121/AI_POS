<?php

declare(strict_types=1);

namespace App\Models;

class PurchaseOrderItem extends Model
{
    public $timestamps = false;

    public function scopeWithReceivedQuantity($query)
    {
        return $query->addSelect(['received_quantity' => GoodsReceiptItem::query()
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
            ->whereColumn('goods_receipts.purchase_order_id', 'purchase_order_items.purchase_order_id')
            ->whereColumn('goods_receipt_items.ingredient_id', 'purchase_order_items.ingredient_id')
            ->selectRaw('COALESCE(SUM(goods_receipt_items.quantity_base), 0)')]);
    }
}
