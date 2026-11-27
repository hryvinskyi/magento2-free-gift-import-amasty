# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2026-11-27

### Added
- A data patch that imports the free gift setup of Amasty Free Gift and Free Bar once, on `setup:upgrade`, inside
  the patch transaction: `ampromo_spent` rules become `free_gift_spent` rules with their gift SKUs; other `ampromo_*`
  rules and active rules whose conditions name an Amasty class are switched off; the Free Bar profile of the lowest
  priority value shown for a converted rule becomes the bar's settings; the spent flags and the cart message are
  mapped, with the Amasty defaults written for those the store never saved; the Amasty gift lines of active carts are
  deleted and those carts recollect their totals; the `ampromo/` settings are deleted.
- A converted rule whose options the free gift action cannot express (a discounted gift, a choice of one SKU, a minimal
  gift price, tax on the original price, shipping charged for the gift) gives every SKU free of charge, and a warning
  names the dropped options.
- One log line for every converted or switched-off rule with its old values, from which the rules can be reverted.
- On a database without the Amasty tables the patch writes nothing and only deletes the `ampromo/` settings.
- A past gift mark for the free gift module: a buy request whose options carry a positive Amasty rule id is a past
  gift, so the cart refuses it on reorder and wish list paths.
- An admin reorder leaves out an order item that was an Amasty gift, also when its product has custom options, which
  the admin order form rebuilds over the rule id; the admin reads the sentence the cart shows for a refused past gift.
- The Free Bar profile's pages the cart progress bar has no page type for (such as `checkout` and `other`) are left out
  of the bar's pages, and a warning names each one.
