<?php

declare(strict_types=1);

/**
 * Build a minimal .ods from table XML, for constructs no fixture carries.
 *
 * @param  string  $tables  one or more <table:table> elements
 * @param  string  $automaticStyles  children of <office:automatic-styles>
 */
function ods_package(string $tables, string $automaticStyles = '', string $mimetype = 'application/vnd.oasis.opendocument.spreadsheet'): string
{
    $ns = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
        .'xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" '
        .'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
        .'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" '
        .'xmlns:number="urn:oasis:names:tc:opendocument:xmlns:datastyle:1.0" '
        .'xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" '
        .'xmlns:dc="http://purl.org/dc/elements/1.1/" '
        .'xmlns:calcext="urn:org:documentfoundation:names:experimental:calc:xmlns:calcext:1.0"';

    $content = '<?xml version="1.0" encoding="UTF-8"?>'
        ."<office:document-content {$ns} office:version=\"1.3\">"
        ."<office:automatic-styles>{$automaticStyles}</office:automatic-styles>"
        ."<office:body><office:spreadsheet>{$tables}</office:spreadsheet></office:body>"
        .'</office:document-content>';

    $path = tempnam(sys_get_temp_dir(), 'holy_ods_').'.ods';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('mimetype', $mimetype);
    $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
    $zip->addFromString('content.xml', $content);
    $zip->close();

    return $path;
}
