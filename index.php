<?php
/**
 * Dashboard - Deals Overview
 * 
 * Main dashboard page showing all tracked items with current prices,
 * discount percentages, and price history statistics.
 */

require_once __DIR__ . '/db.php';
requireAuth();

// Handle search query
$search = isset($_GET['q']) ? trim($_GET['q']) : '';

// Build query
$sql = """
    SELECT 
        i.id,
        i.asin,
        i.title,
        i.url,
        i.category,
        ps.current_price,
        ps.original_price,
        ps.discount_percent,
        ps.scraped_at as last_updated,
        MIN(ps2.current_price) as lowest_price,
        MAX(ps2.current_price) as highest_price
    FROM items i
    JOIN price_snapshots ps ON i.id = ps.item_id
    JOIN (
        SELECT item_id, MAX(scraped_at) as max_scraped_at
        FROM price_snapshots
        GROUP BY item_id
    ) latest ON ps.item_id = latest.item_id AND ps.scraped_at = latest.max_scraped_at
    JOIN price_snapshots ps2 ON i.id = ps2.item_id
    WHERE 1=1
""";

$params = [];

if ($search) {
    $sql .= " AND (i.title LIKE ? OR i.asin LIKE ?)";
    $params = ["%{$search}%", "%{$search}%"];
}

$sql .= """
    GROUP BY i.id, i.asin, i.title, i.url, i.category, 
             ps.current_price, ps.original_price, ps.discount_percent, ps.scraped_at
    ORDER BY ps.discount_percent DESC, ps.scraped_at DESC
    LIMIT 500
""";

$items = dbFetchAll($sql, $params);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Deal Tracker Dashboard</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif; margin: 0; padding: 20px; background: #f5f5f5; }
        .container { max-width: 1400px; margin: 0 auto; }
        h1 { color: #333; margin-bottom: 20px; }
        
        /* Header with search */
        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px; }
        .search-form { display: flex; gap: 10px; }
        .search-form input[type="text"] { padding: 10px 15px; border: 1px solid #ddd; border-radius: 4px; width: 300px; font-size: 14px; }
        .search-form button { padding: 10px 20px; background: #3498db; color: white; border: none; border-radius: 4px; cursor: pointer; }
        .search-form button:hover { background: #2980b9; }
        .btn { display: inline-block; padding: 10px 20px; background: #27ae60; color: white; text-decoration: none; border-radius: 4px; }
        .btn:hover { background: #219a52; }
        
        /* Table */
        .table-container { overflow-x: auto; background: white; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #eee; }
        th { background: #34495e; color: white; position: sticky; top: 0; }
        tr:hover { background: #f8f9fa; }
        
        /* Columns */
        .title-col { min-width: 300px; }
        .price-col { white-space: nowrap; }
        .discount-col { font-weight: bold; }
        .discount-high { color: #e74c3c; }
        .discount-medium { color: #f39c12; }
        .discount-low { color: #27ae60; }
        
        /* Links */
        a { color: #3498db; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .chart-link { color: #9b59b6; }
        
        /* Stats */
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 20px; }
        .stat-card { background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); text-align: center; }
        .stat-value { font-size: 2em; font-weight: bold; color: #3498db; }
        .stat-label { color: #666; margin-top: 5px; }
        
        /* No results */
        .no-results { text-align: center; padding: 40px; color: #999; }
        
        /* Responsive */
        @media (max-width: 768px) {
            .header { flex-direction: column; align-items: stretch; }
            .search-form { flex-direction: column; }
            .search-form input[type="text"] { width: 100%; }
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>🔥 Deal Tracker Dashboard</h1>
        
        <!-- Statistics -->
        <div class="stats">
            <div class="stat-card">
                <div class="stat-value"><?= count($items) ?></div>
                <div class="stat-label">Tracked Items</div>
            </div>
            <?php
            $highDiscount = array_filter($items, fn($i) => $i['discount_percent'] >= 25);
            $avgDiscount = $items ? array_sum(array_column($items, 'discount_percent')) / count($items) : 0;
            ?>
            <div class="stat-card">
                <div class="stat-value"><?= count($highDiscount) ?></div>
                <div class="stat-label">High Discounts (25%+)</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?= number_format($avgDiscount, 1) ?>%</div>
                <div class="stat-label">Average Discount</div>
            </div>
        </div>
        
        <!-- Header with search -->
        <div class="header">
            <form class="search-form" method="get">
                <input type="text" name="q" placeholder="Search by title or ASIN..." value="<?= e($search) ?>">
                <button type="submit">Search</button>
                <?php if ($search): ?>
                    <a href="index.php" style="padding: 10px 20px; background: #95a5a6; color: white; text-decoration: none; border-radius: 4px;">Clear</a>
                <?php endif; ?>
            </form>
            <a href="wishlist.php" class="btn">➕ Add to Wishlist</a>
        </div>
        
        <!-- Items table -->
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th class="title-col">Title</th>
                        <th>ASIN</th>
                        <th>Current Price</th>
                        <th>Original Price</th>
                        <th>Discount</th>
                        <th>Lowest Ever</th>
                        <th>Highest Ever</th>
                        <th>Last Updated</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr>
                            <td colspan="9" class="no-results">
                                <?php if ($search): ?>
                                    No items found matching "<?= e($search) ?>"
                                <?php else: ?>
                                    No items tracked yet. Run the scraper or add items to wishlist.
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $item): ?>
                            <?php
                            $discountClass = $item['discount_percent'] >= 25 ? 'discount-high' : 
                                           ($item['discount_percent'] >= 15 ? 'discount-medium' : 'discount-low');
                            ?>
                            <tr>
                                <td class="title-col">
                                    <a href="<?= e($item['url']) ?>" target="_blank">
                                        <?= e(substr($item['title'], 0, 60)) ?><?= strlen($item['title']) > 60 ? '...' : '' ?>
                                    </a>
                                </td>
                                <td><?= e($item['asin']) ?></td>
                                <td class="price-col">$<?= number_format($item['current_price'], 2) ?></td>
                                <td class="price-col">$<?= number_format($item['original_price'], 2) ?></td>
                                <td class="discount-col <?= $discountClass ?>"><?= number_format($item['discount_percent'], 1) ?>%</td>
                                <td class="price-col">$<?= number_format($item['lowest_price'], 2) ?></td>
                                <td class="price-col">$<?= number_format($item['highest_price'], 2) ?></td>
                                <td><?= date('Y-m-d H:i', strtotime($item['last_updated'])) ?></td>
                                <td>
                                    <a href="chart.php?id=<?= $item['id'] ?>" class="chart-link">📊 View Chart</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        
        <p style="margin-top: 20px; color: #666; font-size: 14px;">
            Showing up to 500 items. Use search to filter.
        </p>
    </div>
</body>
</html>
