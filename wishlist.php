<?php
/**
 * Wishlist Management Page
 * 
 * Allows adding product URLs to track and viewing wishlist items.
 */

require_once __DIR__ . '/db.php';
requireAuth();

$message = '';
$error = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'add':
                $url = trim($_POST['url'] ?? '');
                
                if (empty($url)) {
                    $error = 'Please enter a product URL';
                } else {
                    // Extract ASIN from URL
                    $asin = extractASIN($url);
                    
                    if ($asin) {
                        // Check if already in wishlist
                        $existing = dbFetchOne("SELECT id FROM wishlist WHERE asin = ?", [$asin]);
                        
                        if ($existing) {
                            $error = 'This item is already in your wishlist';
                        } else {
                            // Add to wishlist
                            dbQuery("INSERT INTO wishlist (url, asin) VALUES (?, ?)", [$url, $asin]);
                            $message = 'Item added to wishlist successfully!';
                            
                            // Also add to items table for tracking
                            $itemExists = dbFetchOne("SELECT id FROM items WHERE asin = ?", [$asin]);
                            if (!$itemExists) {
                                // Fetch product title from URL (we'll get it on next scraper run)
                                dbQuery(
                                    "INSERT INTO items (asin, title, url, category, added_from) VALUES (?, ?, ?, 'electronics', 'wishlist')",
                                    [$asin, 'Pending: ' . $asin, $url]
                                );
                            }
                        }
                    } else {
                        $error = 'Could not extract ASIN from URL. Please ensure it\'s a valid product URL.';
                    }
                }
                break;
                
            case 'remove':
                $id = (int)($_POST['id'] ?? 0);
                if ($id) {
                    dbQuery("DELETE FROM wishlist WHERE id = ?", [$id]);
                    $message = 'Item removed from wishlist';
                }
                break;
        }
    }
}

// Fetch all wishlist items with current price info
$wishlistItems = dbFetchAll("""
    SELECT 
        w.id,
        w.url,
        w.asin,
        w.added_at,
        i.title,
        ps.current_price,
        ps.discount_percent,
        ps.scraped_at
    FROM wishlist w
    LEFT JOIN items i ON w.asin = i.asin
    LEFT JOIN (
        SELECT item_id, current_price, discount_percent, scraped_at
        FROM price_snapshots
        WHERE (item_id, scraped_at) IN (
            SELECT item_id, MAX(scraped_at)
            FROM price_snapshots
            GROUP BY item_id
        )
    ) ps ON i.id = ps.item_id
    ORDER BY w.added_at DESC
""");

/**
 * Extract ASIN from various URL formats
 */
function extractASIN($url) {
    // Amazon.ca and similar patterns
    // Pattern 1: /dp/ASIN
    if (preg_match('#/[dp]/([A-Z0-9]{10})(?:[/?]|$)#i', $url, $matches)) {
        return strtoupper($matches[1]);
    }
    
    // Pattern 2: /gp/product/ASIN
    if (preg_match('#/gp/product/([A-Z0-9]{10})(?:[/?]|$)#i', $url, $matches)) {
        return strtoupper($matches[1]);
    }
    
    // Pattern 3: ASIN= in query string
    if (preg_match('#[?&]ASIN=([A-Z0-9]{10})#i', $url, $matches)) {
        return strtoupper($matches[1]);
    }
    
    // Pattern 4: Just the ASIN at the end
    if (preg_match('#([A-Z0-9]{10})$#', $url, $matches)) {
        return strtoupper($matches[1]);
    }
    
    return null;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Wishlist - Deal Tracker</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif; margin: 0; padding: 20px; background: #f5f5f5; }
        .container { max-width: 1200px; margin: 0 auto; }
        
        h1 { color: #333; margin-bottom: 20px; }
        
        /* Messages */
        .message { padding: 15px 20px; border-radius: 4px; margin-bottom: 20px; }
        .message.success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .message.error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
        
        /* Form */
        .add-form { background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .form-group { display: flex; gap: 10px; flex-wrap: wrap; }
        .form-group input[type="url"] { flex: 1; min-width: 300px; padding: 12px 15px; border: 1px solid #ddd; border-radius: 4px; font-size: 14px; }
        .form-group button { padding: 12px 25px; background: #27ae60; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 14px; }
        .form-group button:hover { background: #219a52; }
        .help-text { margin-top: 10px; color: #666; font-size: 13px; }
        
        /* Table */
        .table-container { overflow-x: auto; background: white; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #eee; }
        th { background: #34495e; color: white; }
        tr:hover { background: #f8f9fa; }
        
        /* Buttons */
        .btn { display: inline-block; padding: 6px 12px; border-radius: 4px; text-decoration: none; font-size: 13px; }
        .btn-back { background: #95a5a6; color: white; }
        .btn-back:hover { background: #7f8c8d; }
        .btn-remove { background: #e74c3c; color: white; border: none; cursor: pointer; }
        .btn-remove:hover { background: #c0392b; }
        .btn-view { background: #3498db; color: white; }
        .btn-view:hover { background: #2980b9; }
        
        /* Price badges */
        .price-badge { display: inline-block; padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 13px; }
        .price-badge.good { background: #d4edda; color: #155724; }
        .price-badge.normal { background: #fff3cd; color: #856404; }
        
        /* Responsive */
        @media (max-width: 768px) {
            .form-group { flex-direction: column; }
            .form-group input[type="url"] { min-width: 100%; }
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>📝 Wishlist Management</h1>
        
        <?php if ($message): ?>
            <div class="message success"><?= e($message) ?></div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="message error"><?= e($error) ?></div>
        <?php endif; ?>
        
        <!-- Add Item Form -->
        <div class="add-form">
            <h2 style="margin-top: 0;">Add Product to Wishlist</h2>
            <form method="post" class="form-group">
                <input type="hidden" name="action" value="add">
                <input type="url" name="url" placeholder="Paste product URL here (e.g., https://www.amazon.ca/dp/B08N5WRWNW)" required>
                <button type="submit">➕ Add to Wishlist</button>
            </form>
            <div class="help-text">
                <strong>Supported formats:</strong> Amazon.ca, Amazon.com product URLs. The ASIN will be automatically extracted.
            </div>
            <div style="margin-top: 15px;">
                <a href="index.php" class="btn btn-back">← Back to Dashboard</a>
            </div>
        </div>
        
        <!-- Wishlist Items Table -->
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>ASIN</th>
                        <th>Current Price</th>
                        <th>Discount</th>
                        <th>Last Updated</th>
                        <th>Added</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($wishlistItems)): ?>
                        <tr>
                            <td colspan="7" style="text-align: center; padding: 40px; color: #999;">
                                Your wishlist is empty. Add products above to start tracking them.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($wishlistItems as $item): ?>
                            <?php
                            $discountBadge = '';
                            if ($item['discount_percent'] && $item['discount_percent'] >= 25) {
                                $discountBadge = '<span class="price-badge good">🔥 ' . number_format($item['discount_percent'], 1) . '% OFF</span>';
                            } elseif ($item['discount_percent'] && $item['discount_percent'] >= 10) {
                                $discountBadge = '<span class="price-badge normal">' . number_format($item['discount_percent'], 1) . '% OFF</span>';
                            }
                            ?>
                            <tr>
                                <td>
                                    <?php if ($item['title']): ?>
                                        <?= e(substr($item['title'], 0, 60)) ?><?= strlen($item['title']) > 60 ? '...' : '' ?>
                                    <?php else: ?>
                                        <em>Pending scrape...</em>
                                    <?php endif; ?>
                                </td>
                                <td><code><?= e($item['asin']) ?></code></td>
                                <td>
                                    <?php if ($item['current_price']): ?>
                                        $<?= number_format($item['current_price'], 2) ?>
                                    <?php else: ?>
                                        <em>Not yet scraped</em>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= $discountBadge ?: '—' ?>
                                </td>
                                <td>
                                    <?php if ($item['scraped_at']): ?>
                                        <?= date('M d, Y H:i', strtotime($item['scraped_at'])) ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td><?= date('M d, Y', strtotime($item['added_at'])) ?></td>
                                <td>
                                    <form method="post" style="display: inline;" onsubmit="return confirm('Remove this item from wishlist?');">
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="id" value="<?= $item['id'] ?>">
                                        <button type="submit" class="btn btn-remove">🗑 Remove</button>
                                    </form>
                                    <?php if ($item['title']): ?>
                                        <a href="chart.php?id=<?= $item['id'] ?>" class="btn btn-view" style="margin-left: 5px;">📊 Chart</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        
        <div style="margin-top: 20px; color: #666; font-size: 14px;">
            <p><strong>Note:</strong> Wishlist items are checked during each scraper run. Prices will appear after the first successful scrape.</p>
        </div>
    </div>
</body>
</html>
