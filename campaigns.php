
<?php
/** Harga kampanye yang telah disetujui. Diskon hanya berlaku selama kampanye aktif. */
function muc_campaign_offer(PDO $pdo, int $productId, float $basePrice): array {
    static $cache = [];
    if (isset($cache[$productId])) return $cache[$productId];
    $stmt = $pdo->prepare("SELECT c.id AS campaign_id, c.title, cp.discount_type, cp.discount_value
        FROM campaign_products cp
        INNER JOIN campaigns c ON c.id = cp.campaign_id
        WHERE cp.product_id = ? AND cp.status = 'approved' AND c.status = 'active'
          AND c.starts_at <= NOW() AND c.ends_at >= NOW()
        ORDER BY CASE WHEN cp.discount_type = 'percentage' THEN LEAST(cp.discount_value,100) * ? / 100 ELSE LEAST(cp.discount_value, ?) END DESC
        LIMIT 1");
    $stmt->execute([$productId, $basePrice, $basePrice]);
    $offer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$offer) return $cache[$productId] = ['campaign_id'=>null,'title'=>null,'original_price'=>$basePrice,'discount_amount'=>0.0,'final_price'=>$basePrice];
    $discount = $offer['discount_type'] === 'percentage' ? $basePrice * min(100,(float)$offer['discount_value']) / 100 : min($basePrice,(float)$offer['discount_value']);
    $discount = round($discount, 2);
    return $cache[$productId] = ['campaign_id'=>(int)$offer['campaign_id'],'title'=>$offer['title'],'original_price'=>$basePrice,'discount_amount'=>$discount,'final_price'=>max(0,round($basePrice-$discount,2))];
}
function muc_apply_campaign_offers(PDO $pdo, array &$rows, string $idKey='id', string $priceKey='price'): void {
    foreach ($rows as &$row) {
        $offer = muc_campaign_offer($pdo,(int)$row[$idKey],(float)$row[$priceKey]);
        $row['campaign_id']=$offer['campaign_id']; $row['campaign_title']=$offer['title'];
        $row['original_price']=$offer['original_price']; $row['discount_amount']=$offer['discount_amount']; $row['final_price']=$offer['final_price'];
    }
    unset($row);
}

