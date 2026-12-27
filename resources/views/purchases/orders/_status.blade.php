<x-fx.pill :kind="$order->isLate() ? 'variance' : 'neutral'">{{ $order->isLate() ? 'Late' : \App\Models\Purchases\PurchaseOrder::STATUSES[$order->status] }}</x-fx.pill>
