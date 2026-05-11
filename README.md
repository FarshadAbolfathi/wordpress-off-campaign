# 🎯 Off Campaign Manager for WooCommerce

A powerful WooCommerce plugin for managing discount campaigns with smart product search, conditional pricing, and manual product management.

> 🇮🇷 [نسخه فارسی (Persian README)](README.fa.md)

---

## 📋 Table of Contents

- [Features](#-features)
- [Requirements](#-requirements)
- [Installation](#-installation)
- [Usage Guide](#-usage-guide)
- [Settings](#-settings)
- [Shortcode](#-shortcode)
- [Use Cases](#-use-cases)
- [Security Notes](#-security-notes)
- [FAQ](#-faq)
- [Support](#-support)

---

## ✨ Features

### 🔍 Smart Search
- **Full Persian/UTF-8 multibyte character support**
- Search across product title, excerpt, description, and SKU
- Define multiple keywords at once

### 💰 Two Pricing Modes

#### 1️⃣ Sale Mode
- Writes the sale price directly on the product
- Discount displayed across all parts of the site
- Ideal for general campaigns

#### 2️⃣ Conditional Mode
- Does not modify the original product price
- Discount shown only on specific pages/categories
- Full control over discounted price display
- Ideal for targeted and limited campaigns

### 🎯 Advanced Management
- **Manual product search** with Auto-complete (Select2)
- **Preview** before applying changes
- **Automatic backup** of previous prices
- **Easy price rollback** to original values
- **Price rounding** with configurable precision
- **Minimum price threshold** to prevent discounting cheap products

### 🛡️ Security & Performance
- **Nonce** verification on all forms
- **Sanitize & Escape** on all inputs and outputs
- **Batch processing** to prevent memory issues
- **Compatible with WordPress and WooCommerce standards**
- **Full logging** via WooCommerce Logger

### 📦 Additional Capabilities
- Append to category with **append=true** (preserves existing categories)
- Automatic product tagging (`off-{percent}`)
- **Shortcode** for displaying discounted products
- **Elementor-compatible** and works with all page builders
- **Translation-ready** (i18n) with text-domain: `wc-off-campaign`

---

## 🔧 Requirements

- **WordPress**: 6.0 or higher
- **WooCommerce**: 8.0 or higher
- **PHP**: 8.0 or higher
- **MySQL**: 5.7 or higher

---

## 📥 Installation

### Method 1: Manual Installation

```bash
# 1. Clone the repository
git clone https://github.com/FarshadAbolfathi/wordpress-off-campaign.git

# 2. Copy the plugin folder to WordPress
cp -r wordpress-off-campaign/wc-off-campaign /path/to/wordpress/wp-content/plugins/

# 3. Activate from the WordPress admin panel
```

### Method 2: Via WordPress Admin

1. Log in to your WordPress admin panel
2. Go to **Plugins** → **Add New**
3. Upload the plugin ZIP file
4. Click **Install** and then **Activate**

---

## 📖 Usage Guide

### Accessing the Admin Panel

After activation, navigate to:

**WooCommerce → OFF Campaign**

### Campaign Steps

#### 1️⃣ Configure Parameters

| Field | Description | Example |
|-------|-------------|---------|
| **Keywords** | Search terms (comma-separated) | `brake disc,shock absorber,brake pad,belt` |
| **Discount %** | Discount percentage (1–90) | `30` |
| **Target Category Slug** | Category name | `off` |
| **Apply Mode** | Sale or Conditional | Select one |
| **Search Scope** | Which fields to search | title, excerpt, description, SKU |

#### 2️⃣ Preview

- Click the **Preview** button
- Review the list of found products
- Check prices before and after
- **No database changes are made at this stage**

#### 3️⃣ Apply Campaign

> ⚠️ **Warning:** Always back up your database before applying!

- Click the **Apply** button
- Wait for processing to complete
- Confirm the success message

#### 4️⃣ Product Management

**Remove from OFF category:**
- Click the **Remove from off** button
- To also remove the sale price, check the checkbox

**Rollback prices:**
- Click the **Rollback Prices** button
- All prices will be restored to their original values

### Manual Product Search

To add a specific product:

1. Start typing in the search box (product name or ID)
2. Select the desired product from the dropdown
3. Enter the custom discount percentage
4. Click **Add to off**

The history of recent additions is shown at the bottom.

---

## ⚙️ Settings

### Discount Apply Modes

#### 🔹 Sale Mode (Recommended)

```
✅ Sale price is written directly on the product
✅ Discount is displayed everywhere on the site
✅ Best for general and long-term campaigns
```

#### 🔹 Conditional Mode (Advanced)

```
✅ Product price is not modified
✅ Discount is shown only in a specific context
✅ Full control over discounted price display
✅ Best for limited campaigns and landing pages
```

**Conditional contexts:**
- Archive page of the `off` category
- Shortcode `[off_products]`
- URLs with the parameter `?wcoff_context=1`

### Price Rounding

| Option | Description | Example |
|--------|-------------|---------|
| No rounding | Exact price | 1234.567 → 1234.567 |
| No decimals | Round to integer | 1234.567 → 1235 |
| 1 decimal place | One digit after decimal | 1234.567 → 1234.6 |
| 2 decimal places | Two digits after decimal | 1234.567 → 1234.57 |

### Batch Processing Size

| Product Count | Recommendation |
|---------------|----------------|
| Less than 500 | 300 (default) |
| 500 – 2000 | 200–300 |
| 2000 – 5000 | 100–200 |
| More than 5000 | 50–100 |

> **Note:** If your server is slow or throws timeout errors, reduce this number.

---

## 🎨 Shortcode

### OFF Products Shortcode

```php
[off_products limit="48" columns="4" orderby="date" order="DESC"]
```

#### Parameters:

| Parameter | Default | Description |
|-----------|---------|-------------|
| `limit` | 48 | Number of products to display |
| `columns` | 4 | Number of columns |
| `orderby` | date | Sort by (date, title, price) |
| `order` | DESC | Sort order (ASC, DESC) |

#### Examples:

```php
// Show 12 most recent discounted products
[off_products limit="12" columns="3"]

// Sort by price ascending
[off_products limit="24" orderby="price" order="ASC"]

// Sort alphabetically by title
[off_products limit="20" orderby="title" order="ASC"]
```

### Using with Elementor

1. Add a **Shortcode** widget
2. Enter the shortcode `[off_products]`
3. Set your desired parameters

---

## 💡 Use Cases

### Scenario 1: General Discount Campaign

**Goal:** 30% discount on all brake parts

```
Keywords: brake disc, brake pad, brake flange
Discount %: 30
Mode: Sale ✅
Search scope: All fields ✅

Steps:
1. Preview
2. Review product list
3. Apply
```

### Scenario 2: Special Offer Landing Page

**Goal:** A dedicated page with a 25% discount for an advertising campaign

```
Keywords: shock absorber, spring
Discount %: 25
Mode: Conditional ✅
Search scope: title, SKU

Steps:
1. Apply campaign
2. Create a new page
3. Add shortcode: [off_products limit="20"]
4. Products appear discounted only on this page
```

### Scenario 3: Manual Discount for Specific Products

**Goal:** Add specific products with different discount percentages

```
Steps:
1. Search for product manually
2. Select first product, 20% discount
3. Select second product, 35% discount
4. Products are added to the off category with custom percentages
```

### Scenario 4: Temporary Seasonal Campaign

**Goal:** A 2-week campaign with easy rollback

```
Start:
1. Back up database
2. Apply campaign (Sale mode)
3. Run campaign for 2 weeks

End:
1. Rollback prices
2. Remove from off category (with remove sale checkbox)
```

---

## 🔒 Security Notes

### Before Applying a Campaign

✅ **Database Backup**
```bash
# Via phpMyAdmin or:
mysqldump -u username -p database_name > backup.sql
```

✅ **Test on a Staging Environment**
- Test on a copy of your site first
- Confirm the results are as expected

✅ **Use the Preview Feature**
- Always preview before applying
- Review the product list carefully

### During Use

- Access restricted to users with the **Shop Manager** role
- All forms have **Nonce** protection against CSRF
- All inputs are **sanitized** and outputs are **escaped**
- Uses standard WordPress and WooCommerce APIs

### Uninstalling the Plugin

**Normal uninstall:**
- Only plugin settings are removed
- Prices and meta fields remain untouched

**Hard uninstall:**
```php
// Add to wp-config.php:
define('WCOFF_HARD_UNINSTALL', true);
```
> ⚠️ **Warning:** This will delete all campaign meta fields!

---

## ❓ FAQ

### Q1: Does it work with Variable products?

**Yes!** The plugin supports both simple and variable products.

- For variable products, the discount is applied to each variation individually
- The parent product price is automatically synced

### Q2: Will the product's existing categories be removed?

**No!** The plugin uses `append=true` and only adds the new category.

```
Product was in: Category A, Category B
After applying: Category A, Category B, off ✅
```

### Q3: How do I activate the discount only on a specific page?

Use **Conditional Mode**:

1. Apply the campaign with "Conditional" mode
2. Place the shortcode `[off_products]` on the desired page
3. The discount will only show on that page

### Q4: I'm getting a Timeout error. What should I do?

**Solutions:**

1. Reduce the batch processing size (e.g., from 300 to 100)
2. Increase the PHP time limit:
```php
// In wp-config.php
set_time_limit(300);
```
3. Or upgrade to a more powerful hosting plan

### Q5: Is it compatible with Elementor?

**Yes!** The `[off_products]` shortcode uses the standard WooCommerce template:

- Compatible with all page builders
- Works with all themes
- Inherits styling from the active theme

### Q6: How can I view the logs?

**Path:**
```
WooCommerce → Status → Logs → Select wc-off-campaign
```

All plugin operations (apply, remove, rollback) are logged.

### Q7: Are previous prices saved?

**Yes!** The plugin saves a copy of existing prices before any changes:

- `_wcoff_prev_sale`: previous sale price
- `_wcoff_prev_regular`: previous regular price
- `_wcoff_marked`: date the campaign was applied
- `_wcoff_percent`: discount percentage

Use the "Rollback Prices" button to restore everything to its original state.

---

## 📁 File Structure

```
wc-off-campaign/
├── assets/
│   ├── admin.css              # Admin panel styles
│   └── admin.js               # JavaScript (Ajax, Select2)
├── includes/
│   ├── Admin/
│   │   └── Page.php           # Admin panel UI
│   ├── Service/
│   │   ├── Scanner.php        # Search and preview
│   │   ├── Applier.php        # Apply and manage discounts
│   │   └── ConditionalPricing.php  # Conditional pricing logic
│   ├── Logger.php             # WooCommerce logging system
│   └── helpers.php            # Helper functions
├── languages/
│   └── wc-off-campaign.pot    # Translation template
├── wc-off-campaign.php        # Main plugin file
└── uninstall.php              # Plugin uninstall handler
```

---

## 🛠️ Development & Contributing

### Clone the Project

```bash
git clone https://github.com/FarshadAbolfathi/wordpress-off-campaign.git
cd wordpress-off-campaign
```

### Coding Standards

- **WordPress Coding Standards**
- **WooCommerce Best Practices**
- **PSR-4 Autoloading**
- **Namespaced** with prefix `WCOFF\`

### Testing

Before committing:

1. Test on both simple and variable products
2. Test both Sale and Conditional modes
3. Verify performance with high volume (1000+ products)
4. Test compatibility with the latest WooCommerce version

---

## 📞 Support

### Reporting Bugs

To report issues, please open a GitHub Issue with the following information:

- WordPress version
- WooCommerce version
- PHP version
- Detailed description of the problem
- Steps to reproduce the error
- Screenshots (if possible)

### Feature Requests

Share your ideas via GitHub Issues with the `enhancement` label.

---

## 📄 License

This plugin is released under the GPL v2 or later license.

---

## 🙏 Acknowledgements

Thanks to everyone who has contributed to the development and improvement of this plugin.

Starring the repository is the best way to show your support! ⭐

---

## 📊 Changelog

### Version 1.0.0 (2024-11-05)

**Initial release:**
- ✅ Keyword search with Persian language support
- ✅ Sale and Conditional pricing modes
- ✅ Manual product search
- ✅ Preview and price rollback
- ✅ OFF products shortcode
- ✅ Elementor compatibility
- ✅ Full WooCommerce logging

---

<div align="center">

**Built with ❤️ for the WordPress & WooCommerce community**

[⭐ Star this repo](https://github.com/FarshadAbolfathi/wordpress-off-campaign) | [🐛 Report a Bug](https://github.com/FarshadAbolfathi/wordpress-off-campaign/issues) | [💡 Request a Feature](https://github.com/FarshadAbolfathi/wordpress-off-campaign/issues/new)

</div>
