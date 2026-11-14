# Bulk product deletion

`POST /api/products/bulk-delete` accepts an authenticated JSON body such as
`{"ids":[12,15,23]}` and requires product permissions and admin authorization.
The selection supports up to 1,000 distinct positive IDs.

MKPOS archives eligible products even when some selected products have active
stock reservations for unfinished online orders. Reserved products are skipped.
Rows remain stored with their history; deletion sets `is_active` to false.

Example HTTP 200 response:

```json
{
  "ok": true,
  "deleted_count": 2,
  "deleted_ids": [12, 23],
  "skipped_count": 1,
  "skipped_products": [
    {
      "id": 15,
      "name": "Tea",
      "reason": "Reserved by unfinished online orders. Complete or cancel those orders before deleting this product."
    }
  ]
}
```

An all-reserved selection also returns HTTP 200, with zero deleted products,
empty `deleted_ids`, and the skipped products. Completion consumes reservations;
cancellation releases them. Historical completed or cancelled orders alone do
not prevent archiving. Single-product deletion still rejects a reserved product.

The transaction locks selected product rows in ID order, checks active reservation
totals for the selection in one grouped query, and performs one update for the
eligible IDs. Existing tenant, permission and validation rules still apply:
foreign-tenant, missing or already inactive IDs reject the request before changes.

The frontend removes only the returned deleted IDs. A focused result above the
dialog's list shows deleted/skipped counts; only skipped products remain listed
and selected. Cancel/Close/Escape preserve the remaining selection, filters and
page state. Retry submits only that selection. An all-skipped result causes no
inventory reload or mutation notification. A complete success closes the dialog.
For compatibility with older atomic endpoints, a successful response without
`deleted_ids` treats selected IDs other than explicitly skipped IDs as deleted.

Backend tests cover mixed/all-skipped selections in pending, accepted, packing
and ready-for-pickup states, eligibility after cancellation/completion, preserved
history, invalid IDs, product permissions and tenant isolation. Component tests
cover partial results, all-skipped results, focus, retained selection/search/scroll,
cancel/reopen and successful retries.
