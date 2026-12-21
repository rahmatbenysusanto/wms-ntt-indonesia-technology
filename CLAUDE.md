# Warehouse Management System - Developer Guide

## Price Visibility Feature

### Overview
All prices and nominal values (USD `net_order_price` and IDR `price_idr`) can be hidden from the UI, forms, exports, and APIs via a single environment configuration flag. This feature was implemented to protect pricing information from new management while keeping data intact in the database.

**Status**: Data is preserved in DB; display layer filters prices when flag enabled.

### Configuration

**Environment Variable**: `HIDE_PRICES`
- Default: `false` (prices visible)
- Set to `true` to hide all prices

**Location**: `.env` file
```
HIDE_PRICES=false
```

**Config File**: `config/app.php`
```php
'hide_prices' => (bool) env('HIDE_PRICES', false),
```

### How It Works

**Helper Function**: `shouldHidePrices()` — single source of truth
- Located: `app/Helpers/PriceVisibility.php`
- Auto-loaded via `composer.json` → `autoload.files`
- Returns boolean; checks `config('app.hide_prices')`

**Implementation Strategy**:
1. **Query Level**: Controllers exclude price columns from DB queries using `when()` and `selectRaw()`
2. **Display Level**: Blade templates wrap price displays with `@if (!shouldHidePrices())` guards
3. **Data Integrity**: Prices never deleted; only hidden from retrieval/rendering

### Modified Files

#### Configuration & Helpers
- `.env` → `HIDE_PRICES=false`
- `.env.example` → `HIDE_PRICES=false`
- `config/app.php` → Added `hide_prices` config entry
- `app/Helpers/PriceVisibility.php` → **NEW** helper function

#### Controllers (7 files)
Price queries modified to conditionally exclude/return 0 for price aggregations:
- `InboundController.php` — PO import & exports
- `DashboardCustomerController.php` — Inventory value aggregations
- `DashboardController.php` — Dashboard price calculations
- `GeneralRoomController.php` — Nominal calculations
- `OutboundController.php` — Outbound nominal queries
- `InventoryController.php` — Inventory nominal aggregations (16+ occurrences)
- `Api/WarehouseApiController.php` — API responses

**Pattern**: 
```php
->selectRaw(shouldHidePrices() 
    ? '0 as total' 
    : 'SUM(qty * net_order_price) as total'
)
```

#### Blade Templates (10 files)
Price columns wrapped with `@if (!shouldHidePrices())` guards

### Testing

#### Enable/Disable Prices
1. Set `HIDE_PRICES=true` in `.env`
2. Refresh app; all prices hidden
3. Set `HIDE_PRICES=false`; prices reappear

#### Verify Coverage
- [ ] PO form creation: price input hidden/shown
- [ ] PO detail view: columns removed/added
- [ ] Dashboard: inventory value shows 0 or actual
- [ ] Excel export: price column present/absent
- [ ] PDF export: aging report shows/hides prices
- [ ] API responses: price fields in/out of JSON
- [ ] Database: data unchanged

### Performance

- **Zero overhead when `HIDE_PRICES=false`** — queries identical
- **Minimal `HIDE_PRICES=true`** — `when()` conditional is O(1); smaller payloads
- **Network** — Slightly reduced response size
- **Database** — No impact; data integrity unchanged

### How to Apply to New Code

1. **New price queries**: Wrap in `shouldHidePrices()` conditional
   ```php
   ->selectRaw(shouldHidePrices() ? '0 as price' : 'SUM(...) as price')
   ```

2. **New Blade price displays**: Guard with `@if (!shouldHidePrices())`
   ```blade
   @if (!shouldHidePrices())
       <th>Price</th>
   @endif
   ```

3. **API endpoints**: Exclude price fields
   ```php
   ...(shouldHidePrices() ? [] : ['net_order_price', 'price_idr']),
   ```

---

**Last Updated**: 2026-12-21  
**Feature**: Global Price Hiding via HIDE_PRICES env var  
**Data Deleted**: No (preserved in database)
