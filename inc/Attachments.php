<?php
namespace MassINC\Hiring;

use MassINC\Hiring\Models\Attachment;

defined('ABSPATH') || exit;

/**
 * Validation and private storage for application attachments.
 *
 * Files are saved under a random name in a protected folder inside the
 * uploads directory. They are never served by URL: staff view or download
 * them through GET /massinc/v1/attachments/{id}/preview and /download, which
 * check permissions first.
 */
class Attachments {
    const MAX_BYTES           = 10 * 1024 * 1024;
    const MAX_DOCX_XML_BYTES  = 5 * 1024 * 1024;
    const MAX_DOCX_RELS_BYTES = 1 * 1024 * 1024;
    const MAX_WRITING_SAMPLES = 3;
    const MAX_LINKS           = 5;
    const MAX_URL_LENGTH      = 2048;
    const DIRECTORY           = 'massinc-hiring';

    const MIME_TYPES = [
        'pdf'  => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    /**
     * Group uploaded files by field: resume, cover_letter, writing_samples.
     * Empty file inputs (UPLOAD_ERR_NO_FILE) are ignored.
     *
     * @param array $file_params $_FILES-style array.
     * @return array<string, array[]>
     */
    public static function collect(array $file_params) {
        $grouped = [];
        foreach (['resume', 'cover_letter', 'writing_samples'] as $field) {
            $grouped[$field] = self::flatten($file_params[$field] ?? null);
        }
        return $grouped;
    }

    private static function flatten($entry) {
        if (!is_array($entry) || !isset($entry['name'])) {
            return [];
        }

        // A single input gives scalars; name="field[]" gives parallel arrays.
        if (!is_array($entry['name'])) {
            $entries = [$entry];
        } else {
            $entries = [];
            foreach ($entry['name'] as $i => $name) {
                $entries[] = [
                    'name'     => $name,
                    'type'     => $entry['type'][$i] ?? '',
                    'tmp_name' => $entry['tmp_name'][$i] ?? '',
                    'error'    => $entry['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size'     => $entry['size'][$i] ?? 0,
                ];
            }
        }

        return array_values(array_filter($entries, function ($file) {
            return (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        }));
    }

    /**
     * Trim and drop blank sample links.
     *
     * @param mixed $raw
     * @return string[]
     */
    public static function normalize_links($raw) {
        $raw = is_array($raw) ? $raw : [$raw];
        $links = [];
        foreach ($raw as $link) {
            if (!is_string($link)) {
                continue;
            }
            $link = trim($link);
            if ($link !== '') {
                $links[] = $link;
            }
        }
        return array_values(array_unique($links));
    }

    /**
     * Check everything without writing anything.
     *
     * @return array<string, string> Field name => error message; empty if valid.
     */
    public static function validate(array $files, array $links, ?array $required_fields = null) {
        $errors = [];
        $required_fields = $required_fields ?? \MassINC\Hiring\Models\Job::required_field_defaults();

        $required_messages = [
            'resume'          => 'Please attach your CV or resume.',
            'cover_letter'    => 'Please attach your cover letter.',
            'writing_samples' => 'Please attach at least one writing or content sample.',
        ];
        foreach ($required_messages as $field => $message) {
            if (!empty($required_fields[$field]) && !$files[$field]) {
                $errors[$field] = $message;
            }
        }
        if (!empty($required_fields['sample_url']) && !$links) {
            $errors['sample_url'] = 'Please add at least one link to your writing or content samples.';
        }
        if (count($files['resume']) > 1) {
            $errors['resume'] = 'Only one resume can be attached.';
        }
        if (count($files['cover_letter']) > 1) {
            $errors['cover_letter'] = 'Only one cover letter can be attached.';
        }
        if (count($files['writing_samples']) > self::MAX_WRITING_SAMPLES) {
            $errors['writing_samples'] = 'You can attach up to ' . self::MAX_WRITING_SAMPLES . ' writing samples.';
        }

        foreach ($files as $field => $list) {
            if (isset($errors[$field])) {
                continue;
            }
            foreach ($list as $file) {
                $problem = self::check_file($file);
                if ($problem) {
                    $errors[$field] = $problem;
                    break;
                }
            }
        }

        if (count($links) > self::MAX_LINKS) {
            $errors['sample_url'] = 'You can add up to ' . self::MAX_LINKS . ' links.';
        } else {
            foreach ($links as $link) {
                if (!self::is_valid_link($link)) {
                    $errors['sample_url'] = 'Please enter full links starting with http:// or https://.';
                    break;
                }
            }
        }

        return $errors;
    }

    public static function is_valid_link($link) {
        if (strlen($link) > self::MAX_URL_LENGTH || !filter_var($link, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = wp_parse_url($link, PHP_URL_SCHEME);
        return in_array($scheme, ['http', 'https'], true);
    }

    /**
     * @return string Error message, or '' if the file is acceptable.
     */
    private static function check_file(array $file) {
        $name = sanitize_text_field(wp_basename((string) ($file['name'] ?? '')));
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return '"' . $name . '" is over the 10 MB limit.';
        }
        if ($error !== UPLOAD_ERR_OK) {
            return '"' . $name . '" could not be uploaded. Please try again.';
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_readable($tmp)) {
            return '"' . $name . '" could not be uploaded. Please try again.';
        }

        $extension = self::extension($name);
        if (!isset(self::MIME_TYPES[$extension])) {
            return '"' . $name . '" isn\'t a supported file type. Please upload a PDF or DOCX.';
        }

        $size = filesize($tmp);
        if (!$size) {
            return '"' . $name . '" is empty. Please choose a different file.';
        }
        if ($size > self::MAX_BYTES) {
            return '"' . $name . '" is over the 10 MB limit.';
        }

        // Trust the file's contents, not its name or the browser's MIME type.
        if (!self::matches_signature($tmp, $extension)) {
            return '"' . $name . '" isn\'t a valid ' . strtoupper($extension) . ' file.';
        }

        return '';
    }

    private static function extension($name) {
        return strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
    }

    private static function matches_signature($path, $extension) {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            return false;
        }
        $head = fread($handle, 5);
        fclose($handle);

        if ($extension === 'pdf') {
            return $head === '%PDF-';
        }

        // DOCX is a ZIP archive that contains word/document.xml.
        if (substr((string) $head, 0, 4) !== "PK\x03\x04") {
            return false;
        }
        if (!class_exists('ZipArchive')) {
            return true;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $has_document = $zip->locateName('word/document.xml') !== false;
        $zip->close();
        return $has_document;
    }

    /**
     * Absolute path of the protected storage folder, creating it (and its
     * deny rules) if needed.
     *
     * @return string|\WP_Error
     */
    public static function directory() {
        $uploads = wp_upload_dir(null, false);
        $dir = trailingslashit($uploads['basedir']) . self::DIRECTORY;

        if (!wp_mkdir_p($dir) || !is_writable($dir)) {
            return new \WP_Error('massinc_storage_unavailable', 'Could not save your files. Please try again.', ['status' => 500]);
        }

        // Defense in depth: direct requests are refused where the server
        // honors .htaccess; the random file names cover the rest.
        $guards = [
            'index.php'  => "<?php\n// Silence is golden.\n",
            '.htaccess'  => "# Files are served only through the REST API.\n"
                . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
        ];
        foreach ($guards as $file => $contents) {
            if (!file_exists($dir . '/' . $file)) {
                file_put_contents($dir . '/' . $file, $contents);
            }
        }

        return $dir;
    }

    /**
     * Absolute path for a stored file name, or '' if the name isn't one we generate.
     */
    public static function path_for($stored_name) {
        if (!preg_match('/^[a-f0-9]{32}\.(pdf|docx)$/', (string) $stored_name)) {
            return '';
        }
        $dir = self::directory();
        return is_wp_error($dir) ? '' : $dir . '/' . $stored_name;
    }

    /**
     * Move one validated upload into private storage under a random name.
     *
     * @return array|\WP_Error Attachment data for Attachment::create().
     */
    public static function store(array $file) {
        $dir = self::directory();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $original = sanitize_text_field(wp_basename((string) $file['name']));
        $extension = self::extension($original);
        $stored_name = bin2hex(random_bytes(16)) . '.' . $extension;
        $destination = $dir . '/' . $stored_name;
        $tmp = $file['tmp_name'];

        if (is_uploaded_file($tmp)) {
            $moved = move_uploaded_file($tmp, $destination);
        } elseif (defined('WP_TESTS_DOMAIN')) {
            // The PHPUnit suite can't produce real HTTP uploads.
            $moved = copy($tmp, $destination);
            unlink($tmp);
        } else {
            $moved = false;
        }

        if (!$moved) {
            return new \WP_Error('massinc_storage_failed', 'Could not save your files. Please try again.', ['status' => 500]);
        }
        chmod($destination, 0640);

        return [
            'original_name' => $original,
            'stored_name'   => $stored_name,
            'mime_type'     => self::MIME_TYPES[$extension],
            'size_bytes'    => filesize($destination),
        ];
    }

    /**
     * Store every file and link for an application.
     *
     * @return true|\WP_Error On error the caller should call purge().
     */
    public static function save_all($application_id, array $files, array $links) {
        $kinds = [
            'resume'          => Attachment::KIND_RESUME,
            'cover_letter'    => Attachment::KIND_COVER_LETTER,
            'writing_samples' => Attachment::KIND_WRITING_SAMPLE,
        ];

        foreach ($kinds as $field => $kind) {
            foreach ($files[$field] as $file) {
                $stored = self::store($file);
                if (is_wp_error($stored)) {
                    return $stored;
                }
                $id = Attachment::create(array_merge($stored, [
                    'application_id' => $application_id,
                    'kind'           => $kind,
                ]));
                if (!$id) {
                    @unlink(self::path_for($stored['stored_name']));
                    return new \WP_Error('massinc_attachment_failed', 'Could not save your files. Please try again.', ['status' => 500]);
                }
            }
        }

        foreach ($links as $link) {
            $id = Attachment::create([
                'application_id' => $application_id,
                'kind'           => Attachment::KIND_LINK,
                'url'            => $link,
            ]);
            if (!$id) {
                return new \WP_Error('massinc_attachment_failed', 'Could not save your files. Please try again.', ['status' => 500]);
            }
        }

        return true;
    }

    /**
     * Remove an application's stored files (if not shared by another application)
     * and attachment rows.
     */
    public static function purge($application_id) {
        global $wpdb;
        $application_id = absint($application_id);
        $table = $wpdb->prefix . 'massinc_application_attachments';

        foreach (Attachment::get_for_application($application_id) as $attachment) {
            $stored_name = (string) $attachment->get('stored_name');
            if ($stored_name === '') {
                continue;
            }

            $other_refs = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE stored_name = %s AND application_id != %d",
                    $stored_name,
                    $application_id
                )
            );

            if ($other_refs === 0) {
                $path = self::path_for($stored_name);
                if ($path && file_exists($path)) {
                    unlink($path);
                }
            }
        }
        Attachment::delete_for_application($application_id);
    }

    /**
     * Render a stored DOCX file as a self-contained, escaped HTML document for
     * inline preview inside the staff portal. No external services or scripts
     * are used.
     *
     * @param string $path  Absolute path to a validated .docx file.
     * @param string $title Display filename for the document title.
     * @return string Standalone HTML5 document.
     */
    public static function render_docx_preview($path, $title = '') {
        $fallback_message = 'Preview is not available for this document. Use Download to view the original file.';

        if (!is_readable($path) || !class_exists('ZipArchive') || !class_exists('DOMDocument')) {
            return self::wrap_preview_html($title, '<p class="doc-empty">' . esc_html($fallback_message) . '</p>');
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return self::wrap_preview_html($title, '<p class="doc-empty">' . esc_html($fallback_message) . '</p>');
        }

        $stat = $zip->statName('word/document.xml');
        if (!$stat || ($stat['size'] ?? 0) > self::MAX_DOCX_XML_BYTES) {
            $zip->close();
            return self::wrap_preview_html($title, '<p class="doc-empty">' . esc_html($fallback_message) . '</p>');
        }

        $xml = $zip->getFromName('word/document.xml');
        $rels = self::read_docx_relationships($zip);
        $zip->close();

        if (!is_string($xml) || $xml === '' || preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml)) {
            return self::wrap_preview_html($title, '<p class="doc-empty">' . esc_html($fallback_message) . '</p>');
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return self::wrap_preview_html($title, '<p class="doc-empty">' . esc_html($fallback_message) . '</p>');
        }

        $word_ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $bodies = $dom->getElementsByTagNameNS($word_ns, 'body');
        if ($bodies->length === 0) {
            return self::wrap_preview_html($title, '<p class="doc-empty">' . esc_html($fallback_message) . '</p>');
        }

        $body_html = self::render_docx_blocks($bodies->item(0), $word_ns, $rels);
        if (trim($body_html) === '') {
            $body_html = '<p class="doc-empty">' . esc_html('No readable text was found in this document. Use Download to view the original file.') . '</p>';
        }

        return self::wrap_preview_html($title, $body_html);
    }

    /**
     * Extract safe external hyperlink targets (rId => URL) from a DOCX archive.
     *
     * @return array<string, string>
     */
    private static function read_docx_relationships(\ZipArchive $zip) {
        $stat = $zip->statName('word/_rels/document.xml.rels');
        if (!$stat || ($stat['size'] ?? 0) > self::MAX_DOCX_RELS_BYTES) {
            return [];
        }

        $xml = $zip->getFromName('word/_rels/document.xml.rels');
        if (!is_string($xml) || $xml === '' || preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml)) {
            return [];
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$loaded) {
            return [];
        }

        $rels = [];
        foreach ($dom->getElementsByTagName('Relationship') as $node) {
            $id = $node->getAttribute('Id');
            $target = trim($node->getAttribute('Target'));
            if ($id === '' || $target === '') {
                continue;
            }
            $scheme = strtolower((string) wp_parse_url($target, PHP_URL_SCHEME));
            if (in_array($scheme, ['http', 'https', 'mailto'], true)) {
                $rels[$id] = $target;
            }
        }

        return $rels;
    }

    /**
     * Convert direct block children (paragraphs and tables) of a DOCX container
     * element into escaped HTML.
     */
    private static function render_docx_blocks(\DOMNode $container, $word_ns, array $rels) {
        $html = '';
        $in_list = false;

        foreach ($container->childNodes as $child) {
            if (!$child instanceof \DOMElement || $child->namespaceURI !== $word_ns) {
                continue;
            }

            if ($child->localName === 'p') {
                $is_list = self::docx_paragraph_is_list($child, $word_ns);
                $inner = self::render_docx_paragraph_content($child, $word_ns, $rels);

                if ($is_list) {
                    if ($inner === '') {
                        continue;
                    }
                    if (!$in_list) {
                        $html .= '<ul>';
                        $in_list = true;
                    }
                    $html .= '<li>' . $inner . '</li>';
                    continue;
                }

                if ($in_list) {
                    $html .= '</ul>';
                    $in_list = false;
                }

                if ($inner === '') {
                    continue;
                }

                $tag = self::docx_paragraph_tag($child, $word_ns);
                $html .= '<' . $tag . '>' . $inner . '</' . $tag . '>';
            } elseif ($child->localName === 'tbl') {
                if ($in_list) {
                    $html .= '</ul>';
                    $in_list = false;
                }
                $table_html = self::render_docx_table($child, $word_ns, $rels);
                if ($table_html !== '') {
                    $html .= $table_html;
                }
            }
        }

        if ($in_list) {
            $html .= '</ul>';
        }

        return $html;
    }

    private static function docx_paragraph_is_list(\DOMElement $p, $word_ns) {
        foreach ($p->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->namespaceURI === $word_ns && $child->localName === 'pPr') {
                return $child->getElementsByTagNameNS($word_ns, 'numPr')->length > 0;
            }
        }
        return false;
    }

    private static function docx_paragraph_tag(\DOMElement $p, $word_ns) {
        foreach ($p->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->namespaceURI === $word_ns && $child->localName === 'pPr') {
                $styles = $child->getElementsByTagNameNS($word_ns, 'pStyle');
                if ($styles->length > 0) {
                    $val = strtolower($styles->item(0)->getAttributeNS($word_ns, 'val') ?: $styles->item(0)->getAttribute('w:val'));
                    if ($val === 'title' || $val === 'heading1') {
                        return 'h1';
                    }
                    if ($val === 'subtitle' || $val === 'heading2') {
                        return 'h2';
                    }
                    if ($val === 'heading3') {
                        return 'h3';
                    }
                    if (strpos($val, 'heading') === 0) {
                        return 'h4';
                    }
                }
            }
        }
        return 'p';
    }

    private static function render_docx_paragraph_content(\DOMElement $p, $word_ns, array $rels) {
        $rel_ns = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $html = '';

        foreach ($p->childNodes as $child) {
            if (!$child instanceof \DOMElement || $child->namespaceURI !== $word_ns) {
                continue;
            }

            if ($child->localName === 'r') {
                $html .= self::render_docx_run($child, $word_ns);
            } elseif ($child->localName === 'hyperlink') {
                $rid = $child->getAttributeNS($rel_ns, 'id') ?: $child->getAttribute('r:id');
                $inner = '';
                foreach ($child->childNodes as $sub) {
                    if ($sub instanceof \DOMElement && $sub->namespaceURI === $word_ns && $sub->localName === 'r') {
                        $inner .= self::render_docx_run($sub, $word_ns);
                    }
                }
                if ($inner !== '' && $rid !== '' && isset($rels[$rid])) {
                    $html .= '<a href="' . esc_url($rels[$rid]) . '" target="_blank" rel="noopener noreferrer">' . $inner . '</a>';
                } else {
                    $html .= $inner;
                }
            }
        }

        return $html;
    }

    private static function render_docx_run(\DOMElement $run, $word_ns) {
        $bold = false;
        $italic = false;
        $underline = false;
        $content = '';

        foreach ($run->childNodes as $node) {
            if (!$node instanceof \DOMElement || $node->namespaceURI !== $word_ns) {
                continue;
            }

            if ($node->localName === 'rPr') {
                $bold = self::docx_flag_enabled($node, $word_ns, 'b');
                $italic = self::docx_flag_enabled($node, $word_ns, 'i');
                $u_nodes = $node->getElementsByTagNameNS($word_ns, 'u');
                if ($u_nodes->length > 0) {
                    $val = strtolower($u_nodes->item(0)->getAttributeNS($word_ns, 'val') ?: $u_nodes->item(0)->getAttribute('w:val'));
                    $underline = $val !== 'none';
                }
            } elseif ($node->localName === 't') {
                $content .= esc_html($node->textContent);
            } elseif ($node->localName === 'br' || $node->localName === 'cr') {
                $content .= '<br>';
            } elseif ($node->localName === 'tab') {
                $content .= '&emsp;';
            }
        }

        if ($content === '') {
            return '';
        }
        if ($underline) {
            $content = '<u>' . $content . '</u>';
        }
        if ($italic) {
            $content = '<em>' . $content . '</em>';
        }
        if ($bold) {
            $content = '<strong>' . $content . '</strong>';
        }

        return $content;
    }

    private static function docx_flag_enabled(\DOMElement $rPr, $word_ns, $tag) {
        $nodes = $rPr->getElementsByTagNameNS($word_ns, $tag);
        if ($nodes->length === 0) {
            return false;
        }
        $val = strtolower($nodes->item(0)->getAttributeNS($word_ns, 'val') ?: $nodes->item(0)->getAttribute('w:val'));
        return !in_array($val, ['0', 'false', 'off'], true);
    }

    private static function render_docx_table(\DOMElement $tbl, $word_ns, array $rels) {
        $rows_html = '';
        foreach ($tbl->childNodes as $tr) {
            if (!$tr instanceof \DOMElement || $tr->namespaceURI !== $word_ns || $tr->localName !== 'tr') {
                continue;
            }
            $cells_html = '';
            foreach ($tr->childNodes as $tc) {
                if (!$tc instanceof \DOMElement || $tc->namespaceURI !== $word_ns || $tc->localName !== 'tc') {
                    continue;
                }
                $cells_html .= '<td>' . self::render_docx_blocks($tc, $word_ns, $rels) . '</td>';
            }
            if ($cells_html !== '') {
                $rows_html .= '<tr>' . $cells_html . '</tr>';
            }
        }

        if ($rows_html === '') {
            return '';
        }

        return '<div class="doc-table-wrap"><table><tbody>' . $rows_html . '</tbody></table></div>';
    }

    private static function wrap_preview_html($title, $body_html) {
        $safe_title = esc_html($title !== '' ? $title : 'Document preview');
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $safe_title . '</title>'
            . '<style>'
            . '*{box-sizing:border-box}'
            . 'html,body{margin:0;padding:0;background:#f4f2f0;color:#0c1c35;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:15px;line-height:1.6}'
            . '.doc-page{max-width:780px;margin:24px auto;padding:40px 48px;background:#fff;border:1px solid #e3dfdb;border-radius:6px;box-shadow:0 2px 10px rgba(12,28,53,.06);overflow-wrap:anywhere}'
            . 'h1{font-size:24px;line-height:1.3;margin:0 0 12px;color:#0c1c35}'
            . 'h2{font-size:19px;line-height:1.35;margin:22px 0 8px;color:#0c1c35}'
            . 'h3{font-size:16px;line-height:1.4;margin:18px 0 6px;color:#0c1c35}'
            . 'h4{font-size:15px;line-height:1.4;margin:14px 0 4px;color:#0c1c35}'
            . 'p{margin:0 0 10px}'
            . 'ul{margin:0 0 12px;padding-left:22px}'
            . 'li{margin:0 0 4px}'
            . 'a{color:#1b3257;text-decoration:underline}'
            . '.doc-table-wrap{overflow-x:auto;margin:12px 0}'
            . 'table{width:100%;border-collapse:collapse}'
            . 'td{padding:8px 10px;border:1px solid #e3dfdb;vertical-align:top}'
            . 'td p:last-child,td ul:last-child{margin-bottom:0}'
            . '.doc-empty{color:#676767;text-align:center;padding:32px 0}'
            . '@media(max-width:640px){.doc-page{margin:12px;padding:20px}}'
            . '</style></head><body><main class="doc-page">' . $body_html . '</main></body></html>';
    }
}
