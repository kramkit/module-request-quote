# Quote proposal PDFs

A signed-in buyer or verified guest can open **Quote history** on their request and select **Download Proposal PDF** on a seller offer. Each link uses the displayed offer version. **Open Printable Proposal** opens the same version in a printer-friendly storefront page.

The PDF uses the issuing store's frontend name and includes the request number, offer version, current status of that version, issue date, and expiration in UTC. It shows the original item snapshots, SKUs, selected options, quantities, exact unit prices, line totals, currency, offered subtotal, and seller message. The subtotal excludes tax and shipping. Earlier offers retain their recorded prices and deadlines, even after a newer offer is issued.

## Enable server-generated PDFs

Install mPDF from the Magento project's Composer root if it is missing.

```sh
composer require 'mpdf/mpdf:^8.3.2'
```

Composer checks mPDF's PHP extension requirements for the installation. The PHP web process needs write access to its operating system temporary directory. Check the web process configuration if its PHP runtime differs from the command-line runtime.

The storefront uses the fonts supplied by mPDF. Merchant branding uses the frontend store name, with a fixed document layout and page numbering. Local and remote resource fetching is blocked and quote content is rendered as plain text. PDF bytes are returned directly to the browser as an attachment. A private temporary directory holds renderer caches during generation and is removed on completion or a handled failure.

When mPDF is absent or generation fails, the download link opens the authorized printable proposal and displays a notice. Use the browser's Print command to save that page as a PDF. Server-generated downloads and printable pages are private and use no-store cache headers.

## Verify a store deployment

1. Issue two offers for a test request with different prices, an option containing a Unicode value, and distinct expiration dates. Open the first offer from the buyer's history and check that it is marked superseded and retains its original price and expiration.
2. Repeat from a verified guest's history. Try the copied URL with a different signed-in buyer, a different guest session, and another store view. Verify that each access attempt is denied.
3. Check that the successful download has media type `application/pdf`, the filename `quote-proposal-<request>-v<version>.pdf`, and a private, no-store cache policy.
4. Download an offer with many lines and long options. Confirm that item table headings repeat across pages and that the subtotal, exclusions, and seller message are readable.
5. In a test environment that omits mPDF, open the download link and confirm that the printable proposal displays the same authorized offer revision.
