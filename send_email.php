<?php
/**
 * Email Notification Script
 * 
 * Sends digest emails for deals with discount >= 25%
 * Should be run after the scraper completes (e.g., via cron)
 * 
 * Usage: php send_email.php
 */

require_once __DIR__ . '/db.php';

// Prevent web access if needed (optional - uncomment for CLI-only)
// if (php_sapi_name() !== 'cli') {
//     die('This script should only be run from command line');
// }

/**
 * Send deal notification email
 */
function sendDealEmail() {
    $config = parse_ini_file(__DIR__ . '/config.ini');
    
    $recipient = $config['recipient'] ?? '';
    $fromAddress = $config['from_address'] ?? 'deals@localhost';
    $minDiscountEmail = (int)($config['min_discount_email'] ?? 25);
    
    if (empty($recipient)) {
        echo "Error: No recipient email configured\n";
        return false;
    }
    
    // Get last email timestamp from config table
    $lastEmailSent = getConfigValue('last_email_sent');
    $lastEmailTime = $lastEmailSent ? date('Y-m-d H:i:s', (int)$lastEmailSent) : '1970-01-01 00:00:00';
    
    // Query for new snapshots with discount >= threshold since last email
    $sql = """
        SELECT 
            i.id as item_id,
            i.asin,
            i.title,
            i.url,
            ps.current_price,
            ps.original_price,
            ps.discount_percent,
            ps.is_prime,
            ps.sold_by,
            ps.scraped_at
        FROM price_snapshots ps
        JOIN items i ON ps.item_id = i.id
        LEFT JOIN email_log el ON ps.id = el.price_snapshot_id
        WHERE ps.scraped_at > ?
          AND ps.discount_percent >= ?
          AND el.id IS NULL
        ORDER BY ps.discount_percent DESC, ps.scraped_at DESC
    """;
    
    $deals = dbFetchAll($sql, [$lastEmailTime, $minDiscountEmail]);
    
    if (empty($deals)) {
        echo "No new deals to email.\n";
        return true;
    }
    
    echo "Found " . count($deals) . " deals to email.\n";
    
    // Build HTML email
    $html = buildEmailHtml($deals);
    
    // Email headers
    $headers = [
        'MIME-Version: 1.0',
        'Content-type: text/html; charset=UTF-8',
        'From: ' . $fromAddress,
        'Reply-To: ' . $fromAddress,
        'X-Mailer: PHP/' . phpversion()
    ];
    
    $subject = sprintf("🔥 %d Hot Electronics Deals (%d%%+ Off)", count($deals), $minDiscountEmail);
    
    // Send email
    $success = mail($recipient, $subject, $html, implode("\r\n", $headers));
    
    if ($success) {
        echo "Email sent successfully to {$recipient}\n";
        
        // Log sent emails
        logSentEmails($deals);
        
        // Update last email timestamp
        updateConfigValue('last_email_sent', time());
        
        return true;
    } else {
        echo "Failed to send email. Check server mail configuration.\n";
        return false;
    }
}

/**
 * Build HTML email body
 */
function buildEmailHtml($deals) {
    $baseUrl = getConfig('base_url', 'https://example.com');
    
    $html = '<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 800px; margin: 0 auto; padding: 20px; }
        h1 { color: #e74c3c; border-bottom: 2px solid #e74c3c; padding-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        th { background: #3498db; color: white; padding: 12px; text-align: left; }
        td { padding: 10px; border-bottom: 1px solid #ddd; }
        tr:hover { background: #f5f5f5; }
        .discount { color: #e74c3c; font-weight: bold; }
        .price { color: #27ae60; font-weight: bold; }
        .original-price { text-decoration: line-through; color: #999; }
        .prime { color: #f39c12; }
        a { color: #3498db; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .footer { margin-top: 30px; padding-top: 20px; border-top: 1px solid #ddd; color: #999; font-size: 12px; }
    </style>
</head>
<body>
    <h1>🔥 Today\'s Hot Electronics Deals</h1>
    <p>Found <strong>' . count($deals) . '</strong> deals with ' . $deals[0]['discount_percent'] . '%+ discount!</p>
    
    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th>Current Price</th>
                <th>Original Price</th>
                <th>Discount</th>
                <th>Sold By</th>
                <th>Prime</th>
            </tr>
        </thead>
        <tbody>';
    
    foreach ($deals as $deal) {
        $productUrl = !empty($deal['url']) ? $deal['url'] : "{$baseUrl}/dp/{$deal['asin']}";
        $primeBadge = $deal['is_prime'] ? '✓ Yes' : '—';
        $soldBy = !empty($deal['sold_by']) ? e($deal['sold_by']) : '—';
        
        $html .= '<tr>
            <td><a href="' . e($productUrl) . '" target="_blank">' . e(substr($deal['title'], 0, 80)) . (strlen($deal['title']) > 80 ? '...' : '') . '</a></td>
            <td class="price">$' . number_format($deal['current_price'], 2) . '</td>
            <td class="original-price">$' . number_format($deal['original_price'], 2) . '</td>
            <td class="discount">' . number_format($deal['discount_percent'], 1) . '%</td>
            <td>' . $soldBy . '</td>
            <td class="prime">' . $primeBadge . '</td>
        </tr>';
    }
    
    $html .= '</tbody>
    </table>
    
    <div class="footer">
        <p>This is an automated email from your Deal Tracker system.</p>
        <p>To unsubscribe, modify your notification settings in the dashboard.</p>
        <p>Sent at: ' . date('Y-m-d H:i:s') . '</p>
    </div>
</body>
</html>';
    
    return $html;
}

/**
 * Log sent emails to prevent duplicates
 */
function logSentEmails($deals) {
    dbBeginTransaction();
    
    try {
        $sql = "INSERT INTO email_log (item_id, price_snapshot_id, sent_at) VALUES (?, ?, NOW())";
        $stmt = getDbConnection()->prepare($sql);
        
        foreach ($deals as $deal) {
            // We need to get the snapshot ID - it's not in the select above
            // Let's query it
            $snapshotSql = "SELECT id FROM price_snapshots WHERE item_id = ? AND scraped_at = ? LIMIT 1";
            $snapshot = dbFetchOne($snapshotSql, [$deal['item_id'], $deal['scraped_at']]);
            
            if ($snapshot) {
                $stmt->execute([$deal['item_id'], $snapshot['id']]);
            }
        }
        
        dbCommit();
        echo "Logged " . count($deals) . " emails.\n";
    } catch (Exception $e) {
        dbRollback();
        throw $e;
    }
}

/**
 * Get config value from database
 */
function getConfigValue($key) {
    $sql = "SELECT value FROM config WHERE key_name = ?";
    $result = dbFetchOne($sql, [$key]);
    return $result ? $result['value'] : null;
}

/**
 * Update config value in database
 */
function updateConfigValue($key, $value) {
    $sql = """
        INSERT INTO config (key_name, value) 
        VALUES (?, ?) 
        ON DUPLICATE KEY UPDATE value = ?, updated_at = CURRENT_TIMESTAMP
    """;
    dbQuery($sql, [$key, $value, $value]);
}

// Run the email sender
echo "Starting email notification...\n";
sendDealEmail();
echo "Done.\n";
