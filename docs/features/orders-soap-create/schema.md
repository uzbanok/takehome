# orders table schema — contract source of truth

Captured on 2026-12-04 from the live database (`DATABASE_URL` → MySQL, db
`tileexpert`) inside the dev container with `DESCRIBE orders` and
`SHOW CREATE TABLE orders`. This document fixes the request/response field
contract for the SOAP `CreateOrder`/`UpdateOrder` operations.

## DESCRIBE orders (abbreviated to type/nullability/default)

| # | column | type | NULL | default | extra |
|---|--------|------|------|---------|-------|
| 1 | id | int | NO | NULL | auto_increment, PRI |
| 2 | hash | varchar(32) | NO | NULL | |
| 3 | user_id | int | YES | NULL | |
| 4 | token | varchar(64) | NO | NULL | |
| 5 | number | varchar(10) | YES | NULL | |
| 6 | status | int | NO | 1 | |
| 7 | email | varchar(100) | YES | NULL | |
| 8 | vat_type | int | NO | 0 | |
| 9 | vat_number | varchar(100) | YES | NULL | |
| 10 | tax_number | varchar(50) | YES | NULL | |
| 11 | discount | smallint | YES | NULL | |
| 12 | delivery | double | YES | NULL | |
| 13 | delivery_type | smallint | NO | 0 | |
| 14 | delivery_time_min | date | YES | NULL | |
| 15 | delivery_time_max | date | YES | NULL | |
| 16 | delivery_time_confirm_min | date | YES | NULL | |
| 17 | delivery_time_confirm_max | date | YES | NULL | |
| 18 | delivery_time_fast_pay_min | date | YES | NULL | |
| 19 | delivery_time_fast_pay_max | date | YES | NULL | |
| 20 | delivery_old_time_min | date | YES | NULL | |
| 21 | delivery_old_time_max | date | YES | NULL | |
| 22 | delivery_index | varchar(20) | YES | NULL | |
| 23 | delivery_country | int | YES | NULL | |
| 24 | delivery_region | varchar(50) | YES | NULL | |
| 25 | delivery_city | varchar(200) | YES | NULL | |
| 26 | delivery_address | varchar(300) | YES | NULL | |
| 27 | delivery_building | varchar(200) | YES | NULL | |
| 28 | delivery_phone_code | varchar(20) | YES | NULL | |
| 29 | delivery_phone | varchar(20) | YES | NULL | |
| 30 | sex | smallint | YES | NULL | |
| 31 | client_name | varchar(255) | YES | NULL | |
| 32 | client_surname | varchar(255) | YES | NULL | |
| 33 | company_name | varchar(255) | YES | NULL | |
| 34 | pay_type | smallint | NO | NULL | |
| 35 | pay_date_execution | datetime | YES | NULL | |
| 36 | offset_date | datetime | YES | NULL | |
| 37 | offset_reason | smallint | YES | NULL | |
| 38 | proposed_date | datetime | YES | NULL | |
| 39 | ship_date | datetime | YES | NULL | |
| 40 | tracking_number | varchar(50) | YES | NULL | |
| 41 | manager_name | varchar(20) | YES | NULL | |
| 42 | manager_email | varchar(30) | YES | NULL | |
| 43 | manager_phone | varchar(20) | YES | NULL | |
| 44 | carrier_name | varchar(50) | YES | NULL | |
| 45 | carrier_contact_data | varchar(255) | YES | NULL | |
| 46 | locale | varchar(5) | NO | NULL | |
| 47 | cur_rate | double | YES | 1 | |
| 48 | currency | varchar(3) | NO | EUR | |
| 49 | measure | varchar(3) | NO | m | |
| 50 | name | varchar(200) | NO | NULL | |
| 51 | description | varchar(1000) | YES | NULL | |
| 52 | create_date | datetime | NO | NULL | |
| 53 | update_date | datetime | YES | NULL | |
| 54 | warehouse_data | longtext | YES | NULL | |
| 55 | step | smallint | NO | 1 | |
| 56 | address_equal | tinyint(1) | YES | 1 | |
| 57 | bank_transfer_requested | tinyint(1) | YES | NULL | |
| 58 | accept_pay | tinyint(1) | YES | NULL | |
| 59 | cancel_date | datetime | YES | NULL | |
| 60 | weight_gross | double | YES | NULL | |
| 61 | product_review | tinyint(1) | YES | NULL | |
| 62 | mirror | smallint | YES | NULL | |
| 63 | process | tinyint(1) | YES | NULL | |
| 64 | fact_date | datetime | YES | NULL | |
| 65 | entrance_review | smallint | YES | NULL | |
| 66 | payment_euro | tinyint(1) | YES | 0 | |
| 67 | spec_price | tinyint(1) | YES | NULL | |
| 68 | show_msg | tinyint(1) | YES | NULL | |
| 69 | delivery_price_euro | double | YES | NULL | |
| 70 | address_payer | int | YES | NULL | |
| 71 | sending_date | datetime | YES | NULL | |
| 72 | delivery_calculate_type | smallint | YES | 0 | |
| 73 | full_payment_date | date | YES | NULL | |
| 74 | bank_details | longtext | YES | NULL | |
| 75 | delivery_apartment_office | varchar(30) | YES | NULL | |

## SHOW CREATE TABLE orders

```sql
CREATE TABLE `orders` (
  `id` int NOT NULL AUTO_INCREMENT,
  `hash` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` int DEFAULT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `number` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` int NOT NULL DEFAULT '1',
  `email` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `vat_type` int NOT NULL DEFAULT '0',
  `vat_number` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tax_number` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `discount` smallint DEFAULT NULL,
  `delivery` double DEFAULT NULL,
  `delivery_type` smallint DEFAULT '0',
  `delivery_time_min` date DEFAULT NULL,
  `delivery_time_max` date DEFAULT NULL,
  `delivery_time_confirm_min` date DEFAULT NULL,
  `delivery_time_confirm_max` date DEFAULT NULL,
  `delivery_time_fast_pay_min` date DEFAULT NULL,
  `delivery_time_fast_pay_max` date DEFAULT NULL,
  `delivery_old_time_min` date DEFAULT NULL,
  `delivery_old_time_max` date DEFAULT NULL,
  `delivery_index` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_country` int DEFAULT NULL,
  `delivery_region` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_city` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_address` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_building` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_phone_code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `delivery_phone` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sex` smallint DEFAULT NULL,
  `client_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `client_surname` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `company_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pay_type` smallint NOT NULL,
  `pay_date_execution` datetime DEFAULT NULL,
  `offset_date` datetime DEFAULT NULL,
  `offset_reason` smallint DEFAULT NULL,
  `proposed_date` datetime DEFAULT NULL,
  `ship_date` datetime DEFAULT NULL,
  `tracking_number` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `manager_name` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `manager_email` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `manager_phone` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `carrier_name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `carrier_contact_data` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `locale` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cur_rate` double DEFAULT '1',
  `currency` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'EUR',
  `measure` varchar(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'm',
  `name` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `create_date` datetime NOT NULL,
  `update_date` datetime DEFAULT NULL,
  `warehouse_data` longtext COLLATE utf8mb4_unicode_ci,
  `step` smallint NOT NULL DEFAULT '1',
  `address_equal` tinyint(1) DEFAULT '1',
  `bank_transfer_requested` tinyint(1) DEFAULT NULL,
  `accept_pay` tinyint(1) DEFAULT NULL,
  `cancel_date` datetime DEFAULT NULL,
  `weight_gross` double DEFAULT NULL,
  `product_review` tinyint(1) DEFAULT NULL,
  `mirror` smallint DEFAULT NULL,
  `process` tinyint(1) DEFAULT NULL,
  `fact_date` datetime DEFAULT NULL,
  `entrance_review` smallint DEFAULT NULL,
  `payment_euro` tinyint(1) DEFAULT '0',
  `spec_price` tinyint(1) DEFAULT NULL,
  `show_msg` tinyint(1) DEFAULT NULL,
  `delivery_price_euro` double DEFAULT NULL,
  `address_payer` int DEFAULT NULL,
  `sending_date` datetime DEFAULT NULL,
  `delivery_calculate_type` smallint DEFAULT '0',
  `full_payment_date` date DEFAULT NULL,
  `bank_details` longtext COLLATE utf8mb4_unicode_ci,
  `delivery_apartment_office` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_1` (`delivery_country`),
  KEY `IDX_2` (`user_id`),
  KEY `IDX_3` (`create_date`),
  KEY `IDX_4` (`create_date`,`status`),
  KEY `IDX_5` (`hash`)
) ENGINE=InnoDB AUTO_INCREMENT=131071 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  AVG_ROW_LENGTH=2209 COMMENT='Хранит информацию о заказах'
```

(Comments from the live dump are kept out above; the original column comments
are Cyrillic descriptions of each field and carry no contract semantics.)

## Derived field contract

### Server-managed columns (never accepted from clients)

| column | rule |
|--------|------|
| `id` | DB auto-increment. Create: never accepted. Update: row identifier, mandatory. |
| `create_date` | datetime NOT NULL — set by the server to the current time at insert; returned in responses; never touched by update. |
| `update_date` | datetime NULL — **modification-timestamp column** (detected by name `update_date`); set by the server to the current time on every successful update; never accepted from clients. |

### Validation rules by MySQL type (same rule set for both operations)

| MySQL type | columns | validation | WSDL type |
|------------|---------|------------|-----------|
| int | user_id, status, vat_type, delivery_country, address_payer | integer, signed range −2147483648…2147483647, no coercion | string (digits, documented range) |
| smallint | discount, delivery_type, sex, pay_type, offset_reason, step, mirror, entrance_review, delivery_calculate_type | integer, signed range −32768…32767 | string (digits, documented range) |
| tinyint(1) | address_equal, bank_transfer_requested, accept_pay, product_review, process, payment_euro, spec_price, show_msg | integer, signed range −128…127 | string (digits, documented range) |
| double | delivery, cur_rate, weight_gross, delivery_price_euro | numeric (integer or decimal form), no coercion | string (documented numeric semantics) |
| varchar(n) / char(n) | hash(32), token(64), number(10), email(100), vat_number(100), tax_number(50), delivery_index(20), delivery_region(50), delivery_city(200), delivery_address(300), delivery_building(200), delivery_phone_code(20), delivery_phone(20), client_name(255), client_surname(255), company_name(255), tracking_number(50), manager_name(20), manager_email(30), manager_phone(20), carrier_name(50), carrier_contact_data(255), locale(5), currency(3), measure(3), name(200), description(1000), delivery_apartment_office(30) | string, length ≤ n | string (documented max length) |
| longtext | warehouse_data, bank_details | string, no length cap | string |
| date | delivery_time_min/max, delivery_time_confirm_min/max, delivery_time_fast_pay_min/max, delivery_old_time_min/max, full_payment_date | `YYYY-MM-DD`, real calendar date, no coercion | xsd:date |
| datetime | pay_date_execution, offset_date, proposed_date, ship_date, cancel_date, fact_date, sending_date | `YYYY-MM-DD HH:MM:SS` (or xsd:dateTime lexical `YYYY-MM-DDTHH:MM:SS[.frac]`), real calendar date/time, no coercion | xsd:dateTime |

Strictness: garbage is rejected, never silently coerced (mirrors the
`OrdersGroupedRequest` DTO convention). Numeric columns are typed as
`xsd:string` in the WSDL precisely so that PHP's SOAP decoder cannot silently
cast garbage to 0 before validation reaches the DTO; the documented lexical
format + range semantics above are the contract. All violations are collected
and reported together (no fail-fast).

### CreateOrder

| field | required? |
|-------|-----------|
| hash, token, pay_type, locale, name | **mandatory** (NOT NULL, no default) |
| status, vat_type, delivery_type, currency, measure, cur_rate, step, address_equal, payment_euro, delivery_calculate_type | optional — omitted → DB default applies (1, 0, 0, 'EUR', 'm', 1, 1, 1, 0, 0) |
| every other column | optional — omitted → stored as NULL |

### UpdateOrder

- `id` mandatory (row identifier); unknown id → `Client` fault "order not found".
- Every other contract column optional (partial patch): explicitly provided
  value overwrites the column (explicit null clears nullable columns);
  omitted fields stay unchanged.
- `create_date` never patched; `update_date` refreshed by the server on every
  successful update.

### Operation payload shape

- `CreateOrderRequest` / `UpdateOrderRequest` elements: all contract fields in
  table order (create without `id`/`create_date`/`update_date`; update with
  mandatory `id` only).
- `CreateOrderResponse` / `UpdateOrderResponse`: single `order` element of
  type `Order` carrying **all 75 columns** (`id`, server-managed
  `create_date`/`update_date` included), nullable columns nillable.
