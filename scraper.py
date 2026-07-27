#!/usr/bin/env python3
"""
Deal Scraper and Price Tracking System - Main Scraper Script
=============================================================
A production-ready scraper for e-commerce deals pages with advanced anti-blocking measures.

Features:
- TLS fingerprint impersonation using curl_cffi
- Rotating free proxies with validation
- User-agent rotation
- Random delays with jitter
- Circuit breaker for consecutive failures
- Retry logic with different proxy/UA combinations
- JSON-LD and embedded data parsing preference
- Historical price tracking with discount calculation
- Keepa API integration (optional)

Author: Senior Full-Stack Developer
Version: 1.0.0
"""

import os
import sys
import json
import time
import random
import signal
import logging
import configparser
import re
from datetime import datetime, timedelta
from pathlib import Path
from typing import Optional, Dict, List, Tuple, Any
from urllib.parse import urlparse, parse_qs, urljoin
from concurrent.futures import ThreadPoolExecutor, as_completed

# Third-party imports
try:
    from curl_cffi import requests as curl_requests
    from bs4 import BeautifulSoup
    import mysql.connector
    from mysql.connector import Error as MySQLError
except ImportError as e:
    print(f"Missing required dependency: {e}")
    print("Please run: pip install -r requirements.txt")
    sys.exit(1)


class SignalHandler:
    """Handle graceful shutdown on SIGTERM/SIGINT"""
    
    def __init__(self):
        self.shutdown_requested = False
        signal.signal(signal.SIGTERM, self._handle_signal)
        signal.signal(signal.SIGINT, self._handle_signal)
    
    def _handle_signal(self, signum, frame):
        logging.warning(f"Signal {signum} received. Initiating graceful shutdown...")
        self.shutdown_requested = True
    
    def should_stop(self) -> bool:
        return self.shutdown_requested


class ProxyManager:
    """Manage free proxy pool with validation"""
    
    def __init__(self, proxy_sources: List[str], min_proxies: int = 20):
        self.proxy_sources = proxy_sources
        self.min_proxies = min_proxies
        self.proxies: List[str] = []
        self.validated_proxies: List[str] = []
        self.logger = logging.getLogger(__name__)
    
    def fetch_proxy_lists(self) -> List[str]:
        """Fetch proxies from all configured sources"""
        all_proxies = []
        
        for source_url in self.proxy_sources:
            try:
                # Use curl_cffi with browser impersonation
                response = curl_requests.get(
                    source_url,
                    impersonate="chrome120",
                    timeout=15
                )
                if response.status_code == 200:
                    # Parse proxy list (one per line or comma-separated)
                    lines = response.text.strip().split('\n')
                    for line in lines:
                        line = line.strip()
                        if line and ':' in line and not line.startswith('#'):
                            # Validate basic proxy format
                            parts = line.split(':')
                            if len(parts) >= 2 and parts[1].isdigit():
                                all_proxies.append(line)
            except Exception as e:
                self.logger.warning(f"Failed to fetch proxy list from {source_url}: {e}")
        
        self.proxies = list(set(all_proxies))  # Remove duplicates
        self.logger.info(f"Fetched {len(self.proxies)} unique proxies from sources")
        return self.proxies
    
    def validate_proxy(self, proxy: str, test_url: str = "https://httpbin.org/ip") -> bool:
        """Test if a proxy is working"""
        try:
            response = curl_requests.get(
                test_url,
                proxies={"http": f"http://{proxy}", "https": f"http://{proxy}"},
                impersonate="chrome120",
                timeout=8
            )
            return response.status_code == 200
        except Exception:
            return False
    
    def validate_proxies(self, max_workers: int = 10) -> List[str]:
        """Validate proxies in parallel"""
        if not self.proxies:
            self.fetch_proxy_lists()
        
        self.validated_proxies = []
        self.logger.info(f"Validating {len(self.proxies)} proxies...")
        
        with ThreadPoolExecutor(max_workers=max_workers) as executor:
            future_to_proxy = {
                executor.submit(self.validate_proxy, proxy): proxy 
                for proxy in self.proxies
            }
            
            for future in as_completed(future_to_proxy):
                proxy = future_to_proxy[future]
                try:
                    if future.result():
                        self.validated_proxies.append(proxy)
                except Exception:
                    pass
        
        self.logger.info(f"Validated {len(self.validated_proxies)} working proxies")
        return self.validated_proxies
    
    def get_random_proxy(self) -> Optional[Dict[str, str]]:
        """Get a random validated proxy in requests format"""
        if not self.validated_proxies:
            return None
        
        proxy = random.choice(self.validated_proxies)
        return {
            "http": f"http://{proxy}",
            "https": f"http://{proxy}"
        }


class UserAgentRotator:
    """Rotate user agents randomly"""
    
    def __init__(self, ua_file_path: str):
        self.user_agents: List[str] = []
        self.load_user_agents(ua_file_path)
    
    def load_user_agents(self, file_path: str):
        """Load user agents from file"""
        try:
            with open(file_path, 'r', encoding='utf-8') as f:
                for line in f:
                    line = line.strip()
                    if line and not line.startswith('#'):
                        self.user_agents.append(line)
        except FileNotFoundError:
            logging.warning(f"User agent file not found: {file_path}. Using defaults.")
            self.user_agents = [
                "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
                "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
                "Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0",
            ]
    
    def get_random_ua(self) -> str:
        """Get a random user agent"""
        return random.choice(self.user_agents)


class DatabaseManager:
    """Handle all database operations"""
    
    def __init__(self, config: configparser.ConfigParser):
        self.config = config
        self.connection = None
        self.connect()
    
    def connect(self):
        """Establish database connection"""
        try:
            self.connection = mysql.connector.connect(
                host=self.config.get('database', 'host'),
                port=self.config.getint('database', 'port', fallback=3306),
                user=self.config.get('database', 'user'),
                password=self.config.get('database', 'password'),
                database=self.config.get('database', 'dbname'),
                autocommit=False
            )
            logging.info("Database connection established")
        except MySQLError as e:
            logging.error(f"Database connection failed: {e}")
            raise
    
    def execute_query(self, query: str, params: tuple = None, fetch: bool = False, many: bool = False):
        """Execute a database query with error handling"""
        try:
            cursor = self.connection.cursor(dictionary=True)
            if many:
                cursor.executemany(query, params)
            else:
                cursor.execute(query, params)
            
            if fetch:
                result = cursor.fetchall()
                cursor.close()
                return result
            
            self.connection.commit()
            last_insert_id = cursor.lastrowid
            cursor.close()
            return last_insert_id
        except MySQLError as e:
            self.connection.rollback()
            logging.error(f"Database error: {e}")
            raise
    
    def get_item_by_asin(self, asin: str) -> Optional[Dict]:
        """Get item by ASIN"""
        query = "SELECT * FROM items WHERE asin = %s"
        results = self.execute_query(query, (asin,), fetch=True)
        return results[0] if results else None
    
    def insert_or_update_item(self, asin: str, title: str, url: str, category: str = 'electronics', 
                               added_from: str = 'deals_page') -> int:
        """Insert new item or update existing one"""
        existing = self.get_item_by_asin(asin)
        
        if existing:
            # Update title if changed
            if existing['title'] != title:
                query = "UPDATE items SET title = %s WHERE asin = %s"
                self.execute_query(query, (title, asin))
            return existing['id']
        else:
            query = """INSERT INTO items (asin, title, url, category, added_from) 
                       VALUES (%s, %s, %s, %s, %s)"""
            return self.execute_query(query, (asin, title, url, category, added_from))
    
    def insert_price_snapshot(self, item_id: int, current_price: float, original_price: float,
                              was_price: Optional[float], list_price: Optional[float],
                              discount_percent: float, is_prime: bool, sold_by: Optional[str],
                              source: str, scraped_at: datetime):
        """Insert a new price snapshot"""
        query = """INSERT INTO price_snapshots 
                   (item_id, current_price, original_price, was_price, list_price, 
                    discount_percent, is_prime, sold_by, source, scraped_at)
                   VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)"""
        params = (item_id, current_price, original_price, was_price, list_price,
                  discount_percent, is_prime, sold_by, source, scraped_at)
        self.execute_query(query, params)
    
    def get_historical_average(self, asin: str, days: int = 30, min_snapshots: int = 5) -> Optional[float]:
        """Get average price over last N days if enough snapshots exist"""
        query = """
            SELECT AVG(ps.current_price) as avg_price, COUNT(ps.id) as count
            FROM price_snapshots ps
            JOIN items i ON ps.item_id = i.id
            WHERE i.asin = %s AND ps.scraped_at >= DATE_SUB(NOW(), INTERVAL %s DAY)
        """
        results = self.execute_query(query, (asin, days), fetch=True)
        
        if results and results[0]['count'] >= min_snapshots:
            return float(results[0]['avg_price'])
        return None
    
    def get_wishlist_items(self) -> List[Dict]:
        """Get all wishlist items"""
        query = "SELECT * FROM wishlist ORDER BY added_at DESC"
        return self.execute_query(query, fetch=True)
    
    def update_config(self, key: str, value: str):
        """Update configuration value"""
        query = """INSERT INTO config (key_name, value) 
                   VALUES (%s, %s) 
                   ON DUPLICATE KEY UPDATE value = %s, updated_at = CURRENT_TIMESTAMP"""
        self.execute_query(query, (key, value, value))
    
    def get_config(self, key: str, default: str = '') -> str:
        """Get configuration value"""
        query = "SELECT value FROM config WHERE key_name = %s"
        results = self.execute_query(query, (key,), fetch=True)
        return results[0]['value'] if results else default
    
    def close(self):
        """Close database connection"""
        if self.connection:
            self.connection.close()
            logging.info("Database connection closed")


class KeepaAPI:
    """Keepa API integration for historical price data"""
    
    def __init__(self, api_key: str):
        self.api_key = api_key
        self.base_url = "https://api.keepa.com/rest"
        self.logger = logging.getLogger(__name__)
        self.request_count = 0
        self.max_requests = 1000  # Free tier limit per month
    
    def is_available(self) -> bool:
        """Check if Keepa API is configured"""
        return bool(self.api_key)
    
    def get_product_data(self, asin: str) -> Optional[Dict]:
        """Fetch product data from Keepa API"""
        if not self.api_key or self.request_count >= self.max_requests:
            return None
        
        try:
            response = curl_requests.get(
                f"{self.base_url}/product",
                params={
                    'key': self.api_key,
                    'asin': asin,
                    'domain': 3,  # Amazon.ca
                    'history': 1,
                    'rating': 0,
                    'offers': 0
                },
                impersonate="chrome120",
                timeout=15
            )
            
            if response.status_code == 200:
                data = response.json()
                self.request_count += 1
                
                if data and 'products' in data and len(data['products']) > 0:
                    return data['products'][0]
            else:
                self.logger.warning(f"Keepa API error: {response.status_code}")
        except Exception as e:
            self.logger.error(f"Keepa API request failed: {e}")
        
        return None
    
    def calculate_average_price(self, product_data: Dict, days: int = 90) -> Optional[float]:
        """Calculate average price from Keepa historical data"""
        if not product_data or 'csv' not in product_data:
            return None
        
        csv_data = product_data['csv']
        
        # Keepa CSV format: [date, price, shipping, ...]
        # Date is in Keepa time format (minutes since year 0)
        if len(csv_data) < 3:  # Need at least the header + some data
            return None
        
        price_history = csv_data[3]  # Amazon price history is typically in column 3
        
        if not price_history or len(price_history) < 2:
            return None
        
        # Filter prices from last N days
        now = datetime.now()
        cutoff = now - timedelta(days=days)
        cutoff_keepa_time = self.datetime_to_keepa_time(cutoff)
        
        prices = []
        for i in range(0, len(price_history), 2):
            keepa_time = price_history[i]
            price = price_history[i + 1]
            
            if keepa_time >= cutoff_keepa_time and price > 0:
                # Keepa prices are in cents
                prices.append(price / 100)
        
        if prices:
            return sum(prices) / len(prices)
        
        return None
    
    @staticmethod
    def datetime_to_keepa_time(dt: datetime) -> int:
        """Convert datetime to Keepa time format (minutes since year 0)"""
        # Keepa time is minutes since January 1, year 0
        epoch = datetime(1970, 1, 1)
        delta = dt - epoch
        days_since_epoch = delta.days
        minutes_since_epoch = days_since_epoch * 24 * 60 + dt.hour * 60 + dt.minute
        # Add minutes from year 0 to 1970
        keepa_epoch_offset = 1970 * 365.25 * 24 * 60  # Approximate
        return int(minutes_since_epoch + keepa_epoch_offset)


class DealScraper:
    """Main scraper class with all anti-blocking measures"""
    
    def __init__(self, config_path: str = 'config.ini'):
        self.config = configparser.ConfigParser()
        self.config.read(config_path)
        
        # Setup logging
        self.setup_logging()
        
        # Initialize components
        self.signal_handler = SignalHandler()
        self.ua_rotator = UserAgentRotator(
            self.config.get('scraper', 'user_agents_file', fallback='user_agents.txt')
        )
        self.proxy_manager = ProxyManager(
            self.config.get('scraper', 'proxy_sources').split(',')
        )
        self.db = DatabaseManager(self.config)
        self.keepa = KeepaAPI(self.config.get('keepa', 'api_key', fallback=''))
        
        # Scraper state
        self.consecutive_failures = 0
        self.circuit_breaker_active = False
        self.pages_processed = 0
        self.items_scraped = 0
        self.items_stored = 0
        self.errors = 0
        
        # Configuration
        self.base_url = self.config.get('target', 'base_url')
        self.deals_url = self.config.get('target', 'deals_electronics_url')
        self.max_pages = self.config.getint('scraper', 'max_pages', fallback=100)
        self.min_discount_db = self.config.getint('scraper', 'min_discount_db', fallback=10)
        self.delay_min, self.delay_max = map(
            int, self.config.get('scraper', 'delay_range', fallback='5,15').split(',')
        )
        self.request_timeout = self.config.getint('scraper', 'request_timeout', fallback=30)
        self.max_retries = self.config.getint('scraper', 'max_retries', fallback=2)
        self.circuit_breaker_threshold = self.config.getint('scraper', 'circuit_breaker_threshold', fallback=5)
        self.circuit_breaker_pause = self.config.getint('scraper', 'circuit_breaker_pause', fallback=30)
        
        self.logger = logging.getLogger(__name__)
    
    def setup_logging(self):
        """Configure logging"""
        log_file = self.config.get('paths', 'log_file', fallback='scraper.log')
        logging.basicConfig(
            level=logging.INFO,
            format='%(asctime)s - %(name)s - %(levelname)s - %(message)s',
            handlers=[
                logging.FileHandler(log_file),
                logging.StreamHandler(sys.stdout)
            ]
        )
    
    def get_request_headers(self, user_agent: str, referer: str = None) -> Dict[str, str]:
        """Generate realistic browser headers"""
        headers = {
            'User-Agent': user_agent,
            'Accept': 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language': 'en-US,en;q=0.9',
            'Accept-Encoding': 'gzip, deflate, br',
            'Connection': 'keep-alive',
            'Upgrade-Insecure-Requests': '1',
            'Sec-Fetch-Dest': 'document',
            'Sec-Fetch-Mode': 'navigate',
            'Sec-Fetch-Site': 'none',
            'Sec-Fetch-User': '?1',
            'Cache-Control': 'max-age=0',
        }
        
        if referer:
            headers['Referer'] = referer
        
        return headers
    
    def fetch_page(self, url: str, page_num: int = 1) -> Optional[str]:
        """Fetch a page with all stealth measures"""
        if self.circuit_breaker_active:
            self.logger.warning("Circuit breaker active. Skipping request.")
            return None
        
        proxy = self.proxy_manager.get_random_proxy()
        user_agent = self.ua_rotator.get_random_ua()
        headers = self.get_request_headers(user_agent, referer=self.base_url)
        
        for attempt in range(self.max_retries + 1):
            try:
                # Build URL with pagination parameter
                if page_num > 1:
                    # Different sites use different pagination patterns
                    # Try common patterns
                    if '?' in url:
                        fetch_url = f"{url}&page={page_num}"
                    else:
                        fetch_url = f"{url}?page={page_num}"
                else:
                    fetch_url = url
                
                # Make request with curl_cffi (TLS impersonation)
                response = curl_requests.get(
                    fetch_url,
                    headers=headers,
                    proxies=proxy,
                    impersonate="chrome120",
                    timeout=self.request_timeout,
                    allow_redirects=True
                )
                
                # Check for blocking indicators
                if response.status_code == 503 or 'captcha' in response.text.lower():
                    self.logger.warning(f"Page {page_num} returned 503 or CAPTCHA (attempt {attempt + 1})")
                    self.consecutive_failures += 1
                    
                    if self.consecutive_failures >= self.circuit_breaker_threshold:
                        self.activate_circuit_breaker()
                    
                    if attempt < self.max_retries:
                        time.sleep(random.uniform(3, 7))
                        continue
                    
                    return None
                
                if response.status_code == 200:
                    self.consecutive_failures = 0
                    return response.text
                else:
                    self.logger.warning(f"Page {page_num} returned status {response.status_code}")
                    
            except Exception as e:
                self.logger.error(f"Request failed (attempt {attempt + 1}): {e}")
                if attempt < self.max_retries:
                    time.sleep(random.uniform(2, 5))
                    continue
        
        self.errors += 1
        return None
    
    def activate_circuit_breaker(self):
        """Activate circuit breaker and pause scraping"""
        self.circuit_breaker_active = True
        pause_minutes = self.circuit_breaker_pause
        self.logger.warning(f"Circuit breaker activated. Pausing for {pause_minutes} minutes...")
        
        # Save state to resume later
        self.db.update_config('last_scraper_run', str(int(time.time())))
        
        time.sleep(pause_minutes * 60)
        
        # Refresh proxy pool and reset
        self.proxy_manager.fetch_proxy_lists()
        self.proxy_manager.validate_proxies()
        self.consecutive_failures = 0
        self.circuit_breaker_active = False
        self.logger.info("Circuit breaker reset. Resuming scraping.")
    
    def extract_deals_from_json(self, html_content: str) -> List[Dict]:
        """Extract deal data from embedded JSON structures"""
        deals = []
        soup = BeautifulSoup(html_content, 'lxml')
        
        # Try to find __NEXT_DATA__ (Next.js framework)
        next_data = soup.find('script', id='__NEXT_DATA__')
        if next_data and next_data.string:
            try:
                data = json.loads(next_data.string)
                # Navigate the JSON structure to find deals
                # This is site-specific and may need adjustment
                deals.extend(self.parse_nextjs_data(data))
            except json.JSONDecodeError:
                pass
        
        # Try to find JSON-LD structured data
        json_ld_scripts = soup.find_all('script', type='application/ld+json')
        for script in json_ld_scripts:
            if script.string:
                try:
                    data = json.loads(script.string)
                    deals.extend(self.parse_json_ld(data))
                except json.JSONDecodeError:
                    pass
        
        # Try to find embedded deal widgets (Amazon-specific patterns)
        deal_widgets = soup.find_all('div', {'data-asin': True})
        for widget in deal_widgets:
            deal = self.extract_deal_from_widget(widget)
            if deal:
                deals.append(deal)
        
        # Fallback: parse HTML directly for deal cards
        if not deals:
            deals = self.parse_deals_from_html(soup)
        
        return deals
    
    def parse_nextjs_data(self, data: Dict) -> List[Dict]:
        """Parse Next.js embedded data for deals"""
        deals = []
        
        try:
            # Navigate through the data structure
            # This is highly site-specific
            if 'props' in data:
                props = data['props']
                
                # Look for deals in various possible locations
                for key in ['pageProps', 'initialState', 'deals', 'products']:
                    if key in props:
                        deals.extend(self.extract_deals_recursive(props[key]))
        except Exception as e:
            self.logger.debug(f"Error parsing Next.js data: {e}")
        
        return deals
    
    def extract_deals_recursive(self, obj: Any) -> List[Dict]:
        """Recursively search for deal objects in nested structures"""
        deals = []
        
        if isinstance(obj, dict):
            # Check if this looks like a deal object
            if any(k in obj for k in ['asin', 'productId', 'dealId', 'price', 'title']):
                deal = self.normalize_deal_data(obj)
                if deal and deal.get('asin'):
                    deals.append(deal)
            
            # Recurse into nested objects
            for value in obj.values():
                deals.extend(self.extract_deals_recursive(value))
        
        elif isinstance(obj, list):
            for item in obj:
                deals.extend(self.extract_deals_recursive(item))
        
        return deals
    
    def normalize_deal_data(self, data: Dict) -> Optional[Dict]:
        """Normalize deal data from various formats"""
        try:
            # Extract ASIN (try various field names)
            asin = data.get('asin') or data.get('productId') or data.get('dealId')
            if not asin:
                return None
            
            # Extract title
            title = data.get('title') or data.get('itemName') or data.get('productTitle', '')
            
            # Extract price (handle various formats)
            current_price = self.parse_price(data.get('price') or data.get('dealPrice') or data.get('currentPrice'))
            
            # Extract original/was price
            was_price = self.parse_price(data.get('wasPrice') or data.get('listPrice') or data.get('originalPrice'))
            list_price = self.parse_price(data.get('msrp') or data.get('listPrice'))
            
            # Extract URL
            url = data.get('url') or data.get('productUrl') or ''
            if url and not url.startswith('http'):
                url = urljoin(self.base_url, url)
            
            # Extract other fields
            is_prime = data.get('isPrime') or data.get('prime', False)
            sold_by = data.get('soldBy') or data.get('seller', '')
            rating = data.get('rating') or data.get('averageRating')
            review_count = data.get('reviewCount') or data.get('totalReviews')
            
            return {
                'asin': str(asin),
                'title': str(title).strip(),
                'current_price': current_price,
                'was_price': was_price,
                'list_price': list_price,
                'url': url,
                'is_prime': bool(is_prime),
                'sold_by': str(sold_by).strip() if sold_by else None,
                'rating': float(rating) if rating else None,
                'review_count': int(review_count) if review_count else None,
            }
        except Exception as e:
            self.logger.debug(f"Error normalizing deal data: {e}")
            return None
    
    def parse_json_ld(self, data: Any) -> List[Dict]:
        """Parse JSON-LD structured data"""
        deals = []
        
        if isinstance(data, list):
            for item in data:
                deals.extend(self.parse_json_ld(item))
        elif isinstance(data, dict):
            # Check if this is a Product schema
            if data.get('@type') in ['Product', 'Offer', 'Deal']:
                deal = self.normalize_deal_data(data)
                if deal:
                    deals.append(deal)
            
            # Check for nested items
            if 'itemListElement' in data:
                for element in data['itemListElement']:
                    deals.extend(self.parse_json_ld(element))
            
            if 'offers' in data:
                deals.extend(self.parse_json_ld(data['offers']))
        
        return deals
    
    def extract_deal_from_widget(self, widget) -> Optional[Dict]:
        """Extract deal data from a deal widget/div"""
        try:
            asin = widget.get('data-asin')
            if not asin:
                return None
            
            title_elem = widget.find(['h2', 'h3', 'span'], class_=re.compile(r'title|name', re.I))
            title = title_elem.get_text(strip=True) if title_elem else ''
            
            price_elem = widget.find(class_=re.compile(r'price|deal', re.I))
            current_price = self.parse_price_from_element(price_elem) if price_elem else None
            
            was_price_elem = widget.find(class_=re.compile(r'was|original|list', re.I))
            was_price = self.parse_price_from_element(was_price_elem) if was_price_elem else None
            
            url_elem = widget.find('a', href=True)
            url = urljoin(self.base_url, url_elem['href']) if url_elem else ''
            
            return {
                'asin': asin,
                'title': title,
                'current_price': current_price,
                'was_price': was_price,
                'list_price': None,
                'url': url,
                'is_prime': bool(widget.find(class_=re.compile(r'prime', re.I))),
                'sold_by': None,
                'rating': None,
                'review_count': None,
            }
        except Exception as e:
            self.logger.debug(f"Error extracting deal from widget: {e}")
            return None
    
    def parse_deals_from_html(self, soup: BeautifulSoup) -> List[Dict]:
        """Fallback: parse deals directly from HTML"""
        deals = []
        
        # Look for deal card containers (site-specific selectors)
        deal_cards = soup.find_all('div', class_=re.compile(r'deal-card|product-item|item-cell', re.I))
        
        for card in deal_cards:
            deal = self.extract_deal_from_widget(card)
            if deal and deal.get('asin'):
                deals.append(deal)
        
        return deals
    
    def parse_price(self, price_value: Any) -> Optional[float]:
        """Parse price from various formats"""
        if price_value is None:
            return None
        
        if isinstance(price_value, (int, float)):
            return float(price_value)
        
        if isinstance(price_value, str):
            # Remove currency symbols and commas
            cleaned = re.sub(r'[^\d.]', '', price_value.replace(',', '.'))
            try:
                return float(cleaned) if cleaned else None
            except ValueError:
                return None
        
        return None
    
    def parse_price_from_element(self, element) -> Optional[float]:
        """Parse price from HTML element"""
        if not element:
            return None
        
        text = element.get_text(strip=True)
        return self.parse_price(text)
    
    def calculate_original_price(self, asin: str, deal: Dict) -> Tuple[Optional[float], str]:
        """
        Calculate original price using priority chain:
        1. Historical average (≥5 snapshots in last 30 days)
        2. Keepa API (90-day average)
        3. Platform's "Was" price
        4. List price (MSRP)
        
        Returns: (original_price, source)
        """
        # Priority 1: Historical average
        hist_avg = self.db.get_historical_average(asin, days=30, min_snapshots=5)
        if hist_avg:
            self.logger.debug(f"Using historical average for {asin}: {hist_avg}")
            return hist_avg, 'historical_avg'
        
        # Priority 2: Keepa API
        if self.keepa.is_available():
            keepa_data = self.keepa.get_product_data(asin)
            if keepa_data:
                keepa_avg = self.keepa.calculate_average_price(keepa_data, days=90)
                if keepa_avg:
                    self.logger.debug(f"Using Keepa average for {asin}: {keepa_avg}")
                    return keepa_avg, 'keepa'
        
        # Priority 3: Was price from deal listing
        if deal.get('was_price'):
            self.logger.debug(f"Using was price for {asin}: {deal['was_price']}")
            return deal['was_price'], 'was'
        
        # Priority 4: List price
        if deal.get('list_price'):
            self.logger.debug(f"Using list price for {asin}: {deal['list_price']}")
            return deal['list_price'], 'list'
        
        return None, None
    
    def calculate_discount(self, current_price: float, original_price: float) -> float:
        """Calculate discount percentage"""
        if original_price <= 0:
            return 0.0
        return ((original_price - current_price) / original_price) * 100
    
    def process_deal(self, deal: Dict) -> bool:
        """Process a single deal and store if discount meets threshold"""
        try:
            asin = deal['asin']
            title = deal['title']
            current_price = deal['current_price']
            
            if not asin or not title or current_price is None:
                self.logger.debug(f"Skipping incomplete deal: {asin}")
                return False
            
            # Calculate original price using priority chain
            original_price, source = self.calculate_original_price(asin, deal)
            
            if original_price is None:
                self.logger.debug(f"No valid original price found for {asin}. Skipping.")
                return False
            
            # Calculate discount
            discount_percent = self.calculate_discount(current_price, original_price)
            
            # Check minimum discount threshold
            if discount_percent < self.min_discount_db:
                self.logger.debug(f"Discount {discount_percent:.1f}% below threshold for {asin}")
                return False
            
            # Insert/update item in database
            item_id = self.db.insert_or_update_item(
                asin=asin,
                title=title,
                url=deal.get('url', ''),
                category='electronics',
                added_from='deals_page'
            )
            
            # Insert price snapshot
            scraped_at = datetime.now()
            self.db.insert_price_snapshot(
                item_id=item_id,
                current_price=current_price,
                original_price=original_price,
                was_price=deal.get('was_price'),
                list_price=deal.get('list_price'),
                discount_percent=round(discount_percent, 2),
                is_prime=deal.get('is_prime', False),
                sold_by=deal.get('sold_by'),
                source=source,
                scraped_at=scraped_at
            )
            
            self.items_stored += 1
            self.logger.info(f"Stored deal: {asin} - {title[:50]}... ({discount_percent:.1f}% off)")
            return True
            
        except Exception as e:
            self.logger.error(f"Error processing deal: {e}")
            self.errors += 1
            return False
    
    def scrape_deals_page(self, page_num: int = 1) -> int:
        """Scrape a single deals page and return number of deals found"""
        html_content = self.fetch_page(self.deals_url, page_num)
        
        if not html_content:
            return 0
        
        deals = self.extract_deals_from_json(html_content)
        self.logger.info(f"Page {page_num}: Found {len(deals)} potential deals")
        
        for deal in deals:
            self.items_scraped += 1
            self.process_deal(deal)
        
        return len(deals)
    
    def scrape_wishlist_items(self):
        """Scrape current prices for wishlist items"""
        wishlist = self.db.get_wishlist_items()
        self.logger.info(f"Scraping {len(wishlist)} wishlist items...")
        
        for item in wishlist:
            if self.signal_handler.should_stop():
                break
            
            asin = item['asin']
            self.logger.info(f"Fetching wishlist item: {asin}")
            
            # Construct product URL
            product_url = f"{self.base_url}/dp/{asin}"
            
            # Fetch product page
            html_content = self.fetch_page(product_url, page_num=1)
            if not html_content:
                continue
            
            # Extract current price from page
            soup = BeautifulSoup(html_content, 'lxml')
            
            # Try various price selectors
            price = None
            for selector in ['.a-price-whole', '.a-offscreen', '[data-asin-price]']:
                elem = soup.select_one(selector)
                if elem:
                    price = self.parse_price(elem.get_text())
                    if price:
                        break
            
            if price:
                # Create deal dict for processing
                deal = {
                    'asin': asin,
                    'title': item.get('title', ''),
                    'current_price': price,
                    'was_price': None,
                    'list_price': None,
                    'url': product_url,
                    'is_prime': False,
                    'sold_by': None,
                }
                
                self.process_deal(deal)
            
            # Delay between requests
            delay = random.uniform(self.delay_min, self.delay_max)
            time.sleep(delay)
    
    def run(self):
        """Main scraper execution"""
        self.logger.info("=" * 60)
        self.logger.info("Starting Deal Scraper")
        self.logger.info("=" * 60)
        
        # Initialize proxy pool
        self.logger.info("Fetching and validating proxies...")
        self.proxy_manager.fetch_proxy_lists()
        self.proxy_manager.validate_proxies()
        
        if len(self.proxy_manager.validated_proxies) < 5:
            self.logger.warning("Few validated proxies. Proceeding with caution.")
        
        # Scrape deals pages
        for page in range(1, self.max_pages + 1):
            if self.signal_handler.should_stop():
                self.logger.info("Shutdown requested. Stopping gracefully.")
                break
            
            if self.circuit_breaker_active:
                break
            
            self.logger.info(f"Scraping page {page}/{self.max_pages}")
            deals_found = self.scrape_deals_page(page)
            self.pages_processed += 1
            
            if deals_found == 0:
                self.logger.info(f"No deals found on page {page}. Assuming end of results.")
                break
            
            # Random delay between pages
            delay = random.uniform(self.delay_min, self.delay_max)
            self.logger.info(f"Waiting {delay:.1f}s before next page...")
            time.sleep(delay)
        
        # Scrape wishlist items
        self.scrape_wishlist_items()
        
        # Update last run timestamp
        self.db.update_config('last_scraper_run', str(int(time.time())))
        
        # Print summary
        self.logger.info("=" * 60)
        self.logger.info("SCRAPER SUMMARY")
        self.logger.info("=" * 60)
        self.logger.info(f"Pages processed: {self.pages_processed}")
        self.logger.info(f"Items scraped: {self.items_scraped}")
        self.logger.info(f"Items stored: {self.items_stored}")
        self.logger.info(f"Errors: {self.errors}")
        self.logger.info("=" * 60)
        
        # Cleanup
        self.db.close()


def main():
    """Entry point"""
    # Check for config file
    config_path = 'config.ini'
    if not os.path.exists(config_path):
        print(f"Config file not found: {config_path}")
        print("Please copy config.ini.template to config.ini and configure it.")
        sys.exit(1)
    
    # Run scraper
    scraper = DealScraper(config_path)
    scraper.run()


if __name__ == '__main__':
    main()
