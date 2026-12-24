<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Enums;

/**
 * @api
 */
enum ExportFormat: string
{
    case Txt = 'txt';
    case Md = 'md';
    case Json = 'json';
    case Csv = 'csv';
    case Tsv = 'tsv';
    case Xlsx = 'xlsx';
    case Pdf = 'pdf';
    case Pdfa = 'pdfa';
    case Hocr = 'hocr';
    case Alto = 'alto';
    case PageXml = 'page_xml';
    case Vcf = 'vcf';
    case Ics = 'ics';
    case AuditPdf = 'audit_pdf';
}
