# Contextual Media Metadata

Find images in your WordPress Media Library with missing titles or descriptions. The plugin looks at each image you select and uses excerpts from the published posts and pages where it appears to suggest wording. You can edit the suggestions, apply them individually or in bulk, and undo changes per image.

**[Download the WordPress plugin ZIP](https://github.com/rabrookfield-ctrl/contextual-media-metadata/archive/refs/heads/main.zip)** · Version 0.1.6 · WordPress 6.4+ · PHP 7.4+

Scanning is local. Generating suggestions sends selected images and context to OpenAI using your own API key. **Apply all suggestions** saves every ready suggestion in the results, including your edits. Review them before applying.

**Captions and alt text are never generated or updated.** The plugin updates only the attachment's `post_title` and `post_content`. It does not edit blog posts, rename image files, or embed EXIF/IPTC metadata in the image bytes. These are shared WordPress Media Library fields, not per-post captions or SEO plugin metadata.

## Install

1. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**.
2. Upload the downloaded ZIP without unzipping it. Select **Install Now**, then **Activate Plugin**. Try it on a staging site first.
3. Open **Media → AI Metadata → API and language settings**. Paste your OpenAI API key into the password field and click **Save API key**. Only administrators can save or remove keys. The field stays empty after saving: leaving it blank keeps the current key, and **Remove saved API key** deletes it. Saving makes no OpenAI request.

   Settings keys are stored in the WordPress database, excluded from option autoload, and may be included in database backups. The saved key is never rendered into the admin page, exposed through the plugin REST API, or included in redirects. Restrict database and backup access accordingly.

   Alternatively define `CMM_OPENAI_API_KEY` in `wp-config.php`, or configure `OPENAI_API_KEY` in the PHP server environment. A nonempty server-configured key takes priority over the settings key. Remove saved API key affects only the database copy.

4. Select an image-capable model available to your OpenAI API project. The default is `gpt-4.1-mini`; a replacement must support image input, the Responses API, and Structured Outputs. Choose the metadata language and save settings.
5. Click **Scan media library**. Optionally enable **Also treat filename-style and camera-generated titles as missing** before scanning. The scan makes no OpenAI requests.
6. Select specific images, or use **Select all** to select all supported scan results. **Clear selection** deselects everything. The selected count is shown before generation. Click **Generate selected suggestions**, or generate one image at a time. Read the matching-post list and review note; edit the proposed fields as needed. Click **Apply reviewed metadata** on each image, or use **Apply all suggestions (N)** to save all ready suggestions in the scan results. The bulk action includes your edits, runs one image at a time, stops on the first error, and can be paused with **Stop**. It makes no OpenAI requests. Successfully applied images keep their Undo records; resuming applies only the suggestions that remain ready.

## Missing-field rules

- An image is a candidate when either its title or description is missing.
- Only missing fields are changed. An existing human title is kept when only the description is missing, and vice versa.
- Blank/whitespace-only titles and descriptions with no visible text count as missing. A title exactly matching **Placeholder Image** (ignoring case and repeated whitespace) also counts as missing; longer titles containing that phrase are preserved.
- WordPress usually inserts a filename-based title on upload. The optional filename heuristic matches the attachment's current/original filename, normalizing spaces, underscores, hyphens, and common `-scaled`/`-rotated` suffixes. It also recognizes “Camera FV-5” and “Image” followed by a long numeric ID. This is an approximation, because WordPress does not reliably record whether a human supplied a title. Review these candidates carefully.
- Alt text and captions do not affect eligibility and are not part of any update.

## Context and image handling

The scan first builds an indexed mapping between public posts/pages and attachments. It then checks images in batches. Normal published public custom post types are included. It recognizes featured images, native image/gallery/cover/media-text blocks, nested blocks, published synced/reusable blocks, standard classic `<img>` markup, and classic gallery shortcodes. It does not treat an attachment's `post_parent` as proof that the image is displayed there.

For generation, the plugin uses the 12 most recent matching posts, each contributing a bounded introduction and (where identifiable) nearby image text. The review screen shows the total usage count and the number of contexts actually sent. When no supported usage is found, the model describes the image alone. Multiple posts should inform one broadly applicable title/description; conflicting details are flagged in a review note.

The plugin does not execute post content or shortcodes to collect context. Draft, private, and password-protected posts are excluded. Text inside image files or blog content is treated as untrusted data in the model instructions. AI output still needs human review.

JPEG, PNG, and WebP images must be readable inside the site's local uploads directory. Large images are resized into a temporary copy with a maximum dimension of 1536 pixels; the upload is capped at 8 MB. The original image remains unchanged. Other image formats are listed in the audit but cannot be sent for generation. Offloaded/cloud-only images require an adapter; this release does not download arbitrary image URLs.

## Cost, data, and operation

- Generating explicitly sends the selected image bytes, its existing title/description, the configured language, and bounded public post excerpts to `https://api.openai.com/v1/responses`.
- API usage is billed separately from a ChatGPT subscription. There is no fixed per-image quote or token-cost estimator. Begin with a small selection.
- Requests use `store: false`. This is not a promise of zero provider retention; your OpenAI API project and provider data policies still apply.
- No external requests happen on activation, scanning, applying, or undoing. Generation uses one API request per uncached image with no automatic retries. Timeout requests may still incur charges.
- Both AI title and description output are saved even when only one field is missing. A fresh scan can reuse that output when the missing-field rules change, including the Placeholder Image correction, provided metadata and post context still match. No new paid request is needed for a valid cached suggestion.
- Suggestions are cached until the relevant existing metadata, model/language, or indexed post context changes. Refreshing the page does not automatically repeat a paid request.
- Scanning and bulk generation run while the admin page is open. **Stop** takes effect after the in-flight request returns; it cannot cancel a request already received by OpenAI. Interrupted scans are restarted with **Scan media library**. Completed scans expire after 24 hours.
- Rescan after editing synced blocks or changing usage. Standard post and featured-image edits refresh their own index entries; synced-block dependents are refreshed during a full scan.
- Image metadata changed since generation blocks application of the old suggestion. Undo checks the generated fields before restoring the previous values so later manual edits are preserved. Plugin requests on the same image are locked, but edits by external plugins are not transactionally locked.
- **Recent applied changes** provides undo after reloading the admin page, showing 50 recently modified images at a time. Use **Load more changes** to reach earlier records, including changes from large bulk runs. One previous change per image is retained. A normal site backup is still appropriate before evaluating a new plugin.

## Compatibility and limitations

Requires WordPress 6.4+ and PHP 7.4+, with GD or Imagick for resizing. REST API access and outbound HTTPS to OpenAI must be allowed by the host. This first release is designed for single-site installation; network-wide multisite activation/provisioning is not implemented. Hosts with short PHP request timeouts can interrupt generation (the HTTP timeout is 90 seconds).

Usage detection does not promise complete coverage of custom page-builder fields, theme templates, dynamically selected images, custom shortcodes, registered patterns without expanded content, CSS background images, or CDN-rewritten URLs without native attachment IDs. Use the adapter filter below for custom storage. Automatically generated shared descriptions do not update the HTML of existing posts and do not guarantee SEO effects.

The plugin creates a `${prefix}cmm_usage` index table, stores `_cmm_suggestion` and `_cmm_last_change` attachment metadata, and uses options/transients for settings, scan progress, and processing locks. Deactivation/deletion deliberately retains this data and existing generated text; no destructive uninstall routine is included. Index data can be rebuilt by rescanning. Standard attachment deletion removes its usage index entries.

### Custom page-builder adapter

Add a site-specific filter in a small companion plugin. Only return image IDs actually used by that post; avoid guessing arbitrary numeric IDs from JSON:

```php
add_filter( 'cmm_usage_attachment_ids', function ( $ids, $post ) {
    $custom_image_id = (int) get_post_meta( $post->ID, 'my_image_field', true );
    if ( $custom_image_id ) {
        $ids[] = $custom_image_id;
    }
    return $ids;
}, 10, 2 );
```

## Development and validation

Clone the repository to get the test harness. The installation ZIP omits the tests. Run `php tests/run.php` and `php tests/api-key.php` from this plugin directory. The harness stubs WordPress storage, permissions, and attachment functions to check missing-field rules, response validation, preservation of caption/alt text, stale suggestions, and undo conflicts. It does not replace staging tests with WordPress, a real database, the site's theme/builders, and a live OpenAI API project.

Before production use, verify activation and scanning on staging, generate a few representative images, apply one result, edit a generated field to verify undo protection, and test your site's actual image-reference formats. No real API key is bundled.

Official implementation references:

- https://developers.openai.com/api/docs/guides/images-vision
- https://developers.openai.com/api/docs/guides/structured-outputs
- https://developer.wordpress.org/reference/functions/wp_prepare_attachment_for_js/
- https://developer.wordpress.org/reference/functions/wp_update_post/

[GPL-2.0-or-later](LICENSE)
