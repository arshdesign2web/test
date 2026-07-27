# Deal Scraper and Price Tracking System - README

## Overview

A complete, production-ready deal scraping and price tracking system for Canadian e-commerce sites. This zero-cost solution runs unattended, survives aggressive anti-bot countermeasures, and delivers digest emails plus a private dashboard with historical price charts.

## Features

- **Advanced Anti-Blocking**: Multi-layered stealth system with TLS fingerprint impersonation, rotating proxies, user-agent rotation, and circuit breaker
- **Price History Tracking**: Stores all price snapshots with discount calculation using intelligent fallback chain
- **Email Notifications**: Automated digest emails for high-discount deals (25%+)
- **Private Dashboard**: Web-based admin panel with search, filtering, and interactive Chart.js graphs
- **Wishlist Support**: Manually track specific products
- **Keepa Integration**: Optional integration with Keepa API for historical price data

## Server Requirements

### Minimum Requirements
- Linux server (VPS or dedicated)
- PHP 8.1+ with extensions: `pdo`, `pdo_mysql`, `curl`, `mbstring`
- Python 3.10+
- MySQL 5.7+ or MariaDB 10.3+
- Cron access
- Mail transfer agent (sendmail, postfix, etc.) for email notifications

### Recommended
- 2GB RAM minimum
- SSD storage
- Static IP address (some proxy sources may block dynamic IPs)

## Installation

### 1. Clone/Upload Files

Copy all files to your server:
```bash
cd /var/www/deal-tracker
# Upload files or clone from repository
```

### 2. Create Database

```bash
mysql -u root -p
```

```sql
CREATE DATABASE deal_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dealtracker'@'localhost' IDENTIFIED BY 'your_secure_password';
GRANT ALL PRIVILEGES ON deal_tracker.* TO 'dealtracker'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

Import the schema:
```bash
mysql -u dealtracker -p deal_tracker < schema.sql
```

### 3. Install Python Dependencies

```bash
cd /var/www/deal-tracker
pip3 install -r requirements.txt
```

### 4. Configure the System

Copy the configuration template:
```bash
cp config.ini.template config.ini
```

Edit `config.ini` with your settings:
```ini
[database]
host = localhost
user = dealtracker
password = your_secure_password
dbname = deal_tracker
port = 3306

[target]
base_url = https://www.amazon.ca
deals_electronics_url = https://www.amazon.ca/gp/goldbox?deals-widget=...

[keepa]
api_key = your_keepa_api_key_or_leave_blank

[email]
recipient = your_email@example.com
from_address = deals@yourdomain.com

[scraper]
max_pages = 100
min_discount_db = 10
min_discount_email = 25
delay_range = 5,15

[security]
admin_password = change_this_secure_password
```

**Important**: For production, hash your admin password:
```php
<?php echo password_hash('your_secure_password', PASSWORD_DEFAULT); ?>
```
Then paste the hash into `config.ini`.

### 5. Set Permissions

```bash
chmod 755 /var/www/deal-tracker/*.php
chmod 755 /var/www/deal-tracker/scraper.py
chmod 644 /var/www/deal-tracker/config.ini
chown -R www-data:www-data /var/www/deal-tracker
```

Ensure the log file is writable:
```bash
touch scraper.log
chown www-data:www-data scraper.log
chmod 644 scraper.log
```

### 6. Test the Scraper

Run a test scrape:
```bash
cd /var/www/deal-tracker
python3 scraper.py
```

Check `scraper.log` for output and any errors.

### 7. Test Email Sending

```bash
php send_email.php
```

### 8. Set Up Cron Jobs

Edit crontab:
```bash
crontab -e
```

Add these lines to run the scraper twice daily and send emails:

```cron
# Deal Tracker - Run scraper at 8 AM and 8 PM
0 8,20 * * * cd /var/www/deal-tracker && /usr/bin/python3 scraper.py >> /var/log/deal-trcraper.log 2>&1

# Send email notifications after each scrape (8:15 AM and 8:15 PM)
15 8,20 * * * cd /var/www/deal-tracker && /usr/bin/php send_email.php >> /var/log/deal-tracker-email.log 2>&1
```

### 9. Access the Dashboard

Navigate to `https://yourdomain.com/deal-tracker/` in your browser.

Login with the password you set in `config.ini`.

## File Structure

```
/var/www/deal-tracker/
├── schema.sql              # Database schema
├── config.ini.template     # Configuration template
├── config.ini              # Your configuration (create from template)
├── scraper.py              # Main Python scraper
├── requirements.txt        # Python dependencies
├── user_agents.txt         # User agent strings for rotation
├── db.php                  # PHP database connection
├── index.php               # Dashboard overview
├── chart.php               # Price history chart
├── wishlist.php            # Wishlist management
├── send_email.php          # Email notification script
├── scraper.log             # Scraper log file (created on first run)
└── README.md               # This file
```

## Configuration Options

### Database Section
- `host`: MySQL server hostname
- `port`: MySQL port (default: 3306)
- `user`: Database username
- `password`: Database password
- `dbname`: Database name

### Target Section
- `base_url`: Base URL of the e-commerce site
- `deals_electronics_url`: Full URL to the Electronics deals page

### Keepa Section
- `api_key`: Keepa API key (optional, free tier: 1000 requests/month)
  - Get your key at: https://keepa.com/#!api

### Email Section
- `recipient`: Email address to receive deal notifications
- `from_address`: From address for outgoing emails

### Scraper Section
- `max_pages`: Maximum pages to scrape per run (default: 100)
- `min_discount_db`: Minimum discount % to store in database (default: 10)
- `min_discount_email`: Minimum discount % for email alerts (default: 25)
- `delay_range`: Random delay range between requests in seconds (min,max)
- `circuit_breaker_threshold`: Consecutive failures before pause (default: 5)
- `circuit_breaker_pause`: Pause duration in minutes (default: 30)
- `request_timeout`: HTTP request timeout in seconds (default: 30)
- `max_retries`: Maximum retries per page (default: 2)

### Security Section
- `admin_password`: Password for dashboard access (use hashed value in production)

## Anti-Blocking Techniques

The scraper implements multiple layers of protection:

1. **TLS Fingerprint Impersonation**: Uses `curl_cffi` to mimic Chrome 120's TLS fingerprint
2. **Rotating Proxies**: Fetches and validates free proxies from multiple sources
3. **User-Agent Rotation**: 20+ real browser user agents rotated randomly
4. **Random Delays**: Configurable jitter between requests (5-15 seconds default)
5. **No Cookie Carry-over**: Fresh TLS session per request
6. **Realistic Headers**: Complete browser-like header sets
7. **Circuit Breaker**: Pauses scraping after consecutive failures
8. **Retry Logic**: Retries failed requests with different proxy/UA combinations
9. **JSON Parsing Priority**: Prefers embedded JSON data over HTML parsing

## Troubleshooting

### Scraper Returns No Results
- Check if the deals URL is correct and accessible
- Verify proxies are working (check scraper.log)
- The site may have changed its structure - review HTML parsing logic

### Database Connection Errors
- Verify MySQL credentials in config.ini
- Ensure MySQL user has proper permissions
- Check if MySQL service is running

### Emails Not Sending
- Verify mail transfer agent is installed and configured
- Check spam folder for delivered emails
- Test with: `echo "Test" | mail -s "Test Subject" your@email.com`

### Dashboard Shows Login Error
- Ensure session is started (PHP sessions enabled)
- Check admin_password in config.ini
- Try clearing browser cookies/cache

### Too Many CAPTCHAs
- Increase delay_range in config.ini
- Reduce max_pages per run
- Consider using residential proxies if free proxies fail consistently

## Proxy Reliability Notes

Free proxies have inherent limitations:
- High failure rate (expect 50-80% to be non-functional)
- Short lifespan (may work for minutes to hours)
- Potential security risks (avoid sending sensitive data)

For production use, consider:
- Running the scraper more frequently with fewer pages per run
- Using a paid residential proxy service ($10-50/month)
- Implementing proxy rotation from multiple sources

## Security Considerations

1. **Change Default Password**: Always hash your admin password
2. **Restrict Dashboard Access**: Use `.htaccess` or firewall rules to limit IP access
3. **Secure config.ini**: Set restrictive file permissions (644 or 640)
4. **Use HTTPS**: Always serve the dashboard over HTTPS
5. **Regular Updates**: Keep PHP, Python, and dependencies updated

## Maintenance

### Daily
- Monitor scraper.log for errors
- Check email delivery

### Weekly
- Review proxy performance
- Clean up old price snapshots if database grows too large:
  ```sql
  DELETE FROM price_snapshots WHERE scraped_at < DATE_SUB(NOW(), INTERVAL 90 DAY);
  ```

### Monthly
- Update user_agents.txt with fresh browser versions
- Review and update proxy sources if needed
- Check Keepa API usage if enabled

## Extending the System

### Adding New Categories
1. Add new category URL to config.ini
2. Modify scraper to handle multiple categories
3. Update database queries as needed

### Custom Notifications
- Modify `send_email.php` to add SMS via Twilio
- Add webhook support for Slack/Discord notifications

### Additional Metrics
- Track review count changes
- Monitor seller ratings
- Add stock availability tracking

## License

This project is provided as-is for educational purposes. Use responsibly and respect website terms of service.

## Support

For issues and questions:
1. Check scraper.log and PHP error logs first
2. Verify all configuration settings
3. Test components individually (scraper, email, database)

---

**Disclaimer**: This tool is for personal use only. Respect the target website's robots.txt and terms of service. Do not use for commercial scraping without permission.
