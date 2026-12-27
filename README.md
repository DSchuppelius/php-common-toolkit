# php-common-toolkit

General-purpose PHP utility toolkit providing platform-agnostic helpers, CSV processing, and executable wrappers.

[![PHP](https://img.shields.io/badge/PHP-8.1%2B-blue)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

---

## Features

- **CSV Processing**: Fluent builders and parsers for CSV documents with strict field typing
- **Executable Wrappers**: Platform-agnostic integration with external tools (ImageMagick, TIFF tools, PDF tools)
- **Helper Utilities**: Bank validation (IBAN, BIC, BLZ), currency formatting, string manipulation
- **Enum Support**: Typed enums with factory methods (CurrencyCode, CountryCode, CreditDebit, LanguageCode)
- **XML Builders**: Extended DOM document builder for structured XML generation
- **Bundesbank Data**: Auto-downloading BLZ/BIC data with expiry tracking
- **Identifier & URL Checks**: `StringHelper::isUuid()`, `WebLinkHelper::isAbsoluteIri()` and `::origin()` for IRI/URL validation
- **Fuzzy Matching**: `StringHelper::similarity()` returns a normalised similarity score for two strings
- **HTML to Text**: `StringHelper::htmlToText()` turns HTML (mail bodies, OneNote pages) into readable text — paragraphs, `<br>`, table rows and list items become lines (`- ` bullets), scripts, styles and comments are dropped, entities are decoded; `::stripHtml()` remains the single-line variant; optional link targets (`Text (https://…)`, only http/https/mailto) and blank lines between paragraphs
- **HTML Sanitizer**: `HTMLSanitizer` rebuilds untrusted HTML from an immutable allowlist (`HTMLSanitizerPolicy`, preset `richText()`), checks link targets (`HTMLSanitizer::allowsHref()`), enforces byte/tag/depth limits and gives the same safety on `Dom\HTMLDocument` (PHP ≥ 8.4) and libxml2
- **Person Names**: `PersonNameHelper::split()` breaks a free-text name into salutation (`mr`/`ms`, German, English, French, Spanish, Italian), academic title, first name, middle names and last name (particles such as von/van/de start the last name, "Last, First" is recognised); `::splitSalutation()` separates a salutation line such as "Herr Dr."; `::join()` reassembles a name without the salutation
- **iCalendar**: `ICalendarParser` reads `.ics` data (folding, escapes, TZID incl. Windows names, all-day, DURATION); `Document::expand()` resolves series (RRULE DAILY/WEEKLY/MONTHLY/YEARLY with BYDAY/BYMONTHDAY/BYMONTH/BYSETPOS, RDATE, EXDATE, RECURRENCE-ID); `Document::getMethod()` gives the iTIP method (REQUEST, REPLY, CANCEL …) and `Event::getSequence()` the revision for scheduling messages; `Document::getTodos()` gives the VTODOs (due, completion, progress, priority, class, RELATED-TO) with the same date rules
- **Creditor Reference (ISO 11649)**: `CreditorReferenceHelper::create()` / `::isValid()` / `::format()` / `::extract()` — build RF references from an identifier, check MOD 97-10 digits, print in groups of four and find them in remittance text
- **Check Digits (ISO/IEC 7064 MOD 97-10)**: `CheckDigitHelper::mod97CheckDigits()` / `::isValidMod97()` / `::mod97Remainder()` — the arithmetic behind IBAN, RF reference, SEPA creditor identifier, LEI and Leitweg-ID (letters A = 10 … Z = 35, either case); the format helpers above use it
- **CEF (SIEM)**: `CEFGenerator::line()` writes Common Event Format lines with header and extension escaping
- **ZIP Entry Filtering**: `ZipFile::readEntries()` / `::readEntriesFromFile()` / `::extract()` with a `skipEntry` callback — inspect archives entry by entry and skip unsafe or unwanted members before extraction
- **Value Objects**: typed wrappers such as `WasteCode` (European waste catalogue)
- **Data URLs**: `DataUrlHelper::decode()` / `::parse()` / `::encode()` — strict RFC 2397 decoding with size limit and content-based type check (e.g. signature images from a canvas)
- **EPC QR (Girocode)**: `EpcQrBuilder` writes the payload, `EpcQrParser::parse()` / `::tryParse()` reads it back (EPC069-12 version 001/002, charsets 1–8 converted to UTF-8, the builder's limits, IBAN check digits reported via `isIbanValid()`, amount as decimal string)
- **Outlook .msg**: `OutlookMessageParser` reads MS-OXMSG messages in pure PHP into a format-neutral `Entities\Mail\Message` (sender with SMTP preference, To/Cc/Bcc, date, Message-ID, headers, text and HTML body, attachments, embedded messages), with limits for file size, attachment count/bytes and nesting depth; `CompoundFileReader` is the underlying MS-CFB reader (also for other OLE2 containers)
- **Internet mail .eml**: `EmlMessageParser` reads RFC 5322/MIME messages in pure PHP (no ext-imap) into the same `Entities\Mail\Message` (RFC 2047 headers, RFC 2231 parameters, base64/quoted-printable, charsets, embedded `message/rfc822`), linear in the input and with limits for file size, attachments, nesting depth and MIME structure; `assertStructure()` is the cheap check for uploads
- **mbox**: `MboxReader` splits mbox files (mboxrd quoting, LF/CRLF) into raw messages for the `EmlMessageParser`, streaming from file, stream or string as a generator, with limits for message size (skipped and reported) and message count
- **Authentication-Results**: `AuthenticationResultsParser` reads `Authentication-Results` (RFC 8601) and `ARC-Authentication-Results` (RFC 8617) — comments, quoted strings, method versions, `reason=`, properties, `none`, and the Microsoft 365 form without authserv-id; `::selectTrusted()` returns the topmost header of your own server and never looks below it
- **RSS and Atom**: `FeedParser::fromString()` / `::tryFromString()` reads RSS 0.9x/2.0, RSS 1.0 (RDF) and Atom 1.0 into `Entities\Feed\Feed` and `FeedItem` — plain-text titles and summaries, UTC dates, categories, size and item limits, no network and no entity declarations; links stay as the feed gives them
- **Invoice Text**: `VatNumberHelper::extractVatIds()`, `TaxNumberHelper::extractStNrs()` and `AddressHelper::extractBlocks()` find VAT IDs, German tax numbers and address blocks in extracted text; `CompanyNameHelper` recognises legal forms as word sequences and compares or finds company names; `StringHelper::matchingKeywords()` with word-start and whole-word modes
- **Line Diff and Redaction**: `DiffHelper::lines()` / `::sequence()` (LCS with a cell limit), `Media\ImageRedactHelper::redact()` blacks out regions in JPEG, PNG and WebP after applying the EXIF orientation (needs `ext-gd`)
- **Domains**: `DomainHelper` normalises domain names (UTS #46, Punycode both ways), finds public suffix and registrable domain (Public Suffix List, bundled, plus shared tenant platforms such as `onmicrosoft.com`) and builds the UTS #39 confusable skeleton; `DomainSimilarityIndex` finds look-alikes of many known domains (confusable characters, mixed scripts, `rn`/`m`, `vv`/`w`, `0`/`o`, `1`/`l`, hyphens, small edit distance, other TLD, known domain as subdomain) — offline, no network

---

## Architecture

```text
src/
├── Builders/           # Fluent document builders (CSV, HTML, XLSX, XML, Payment/EPC QR)
├── Contracts/          # Abstract base classes and interfaces
├── Entities/           # Immutable domain models (CompoundFile, CSV, Executables, HTML, ICalendar, Mail, Payment, XLSX, XML)
├── Enums/              # Typed enums with factory methods
├── Exceptions/         # Exceptions (Parsers)
├── Generators/         # Document generators (CEF, CSV, XLSX, XML)
├── Helper/             # Utility classes (Data, FileSystem, Geo, Media, Office, Shell, Java, Platform)
├── Parsers/            # Document parsers (Authentication-Results, Compound File, CSV, HTML, ICalendar, Outlook .msg, Internet mail .eml, mbox, Payment/EPC QR, XLSX, XML)
├── PHPStan/            # PHPStan rules: processes only via Shell, toolkit helpers instead of raw PHP functions
├── Traits/             # Reusable traits
└── ValueObjects/       # Typed value objects (Gtin, IpAddress, ByteSize, Duration, ...)
```

---

## Requirements

The following tools are required to successfully run `dschuppelius/php-common-toolkit`:

### 1. TIFF Tools

Required for processing and handling TIFF files.

- **Windows**: [GnuWin32 TIFF Tools](https://gnuwin32.sourceforge.net/packages/tiff.htm)
- **Debian/Ubuntu**:

  ```bash
  apt install libtiff-tools
  ```

### 2. Xpdf

Required for handling PDF files.

- **Windows**: [Xpdf Download](https://www.xpdfreader.com/download.html)
- **Debian/Ubuntu**:

  ```bash
  apt install xpdf
  ```

### 3. ImageMagick

For converting and processing image files.

- **Windows**: [ImageMagick Installer](https://imagemagick.org/archive/binaries/ImageMagick-7.1.1-39-Q16-HDRI-x64-dll.exe)
- **Debian/Ubuntu**:

  ```bash
  apt install imagemagick-6.q16hdri
  ```

### 4. muPDF Tools

For processing PDF and XPS documents.

- **Debian/Ubuntu**:

  ```bash
  apt install mupdf-tools
  ```

### 5. QPDF

For advanced PDF manipulation and processing.

- **Windows**: [QPDF Download](https://github.com/qpdf/qpdf/releases)
- **Debian/Ubuntu**:

  ```bash
  apt install qpdf
  ```

### Install the Toolkit into your Project

The Toolkit requires a PHP version of 8.2 or higher. The recommended way to install the SDK is through [Composer](http://getcomposer.org).

```bash
composer require dschuppelius/php-common-toolkit
```

---

## Usage Examples

### Value Objects

Immutable, exakt rechnende Value Objects unter `CommonToolkit\ValueObjects` —
Konstruktion über benannte Factories (`of()` wirft bei ungültiger Eingabe,
`tryFrom()`/`ofNullable()` liefern `null`). Sensible Identifikatoren (`Iban`,
`EmailAddress`, `PhoneNumber`, `VatNumber`, `CreditorIdentifier`,
`GermanTaxId`, `GermanTaxNumber`) implementieren bewusst weder `Stringable`
noch `JsonSerializable` — Klarwert nur über `getValue()`, Anzeige über
`masked()`.

```php
use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\{Decimal, ExchangeRate, Money, Percentage, Quantity};

// Decimal: exakte bcmath-Arithmetik, kein float
Decimal::of('0.1')->plus(Decimal::of('0.2'))->getValue();   // "0.3"
Decimal::of('1.234,56')->getValue();                        // "1234.56" (DE-Format)
Decimal::of('10')->dividedBy(Decimal::of('3'), 2)->getValue(); // "3.33"

// Percentage: delegiert Geldrechnung an Money
$vat = Percentage::of(19);
$vat->amountOf(Money::of('8.15', CurrencyCode::Euro))->getAmount(); // "1.55"
$vat->addTo(Money::of('100.00', CurrencyCode::Euro))->getAmount();  // "119.00"

// Quantity: Menge + Einheit, Arithmetik nur bei gleicher Einheit
$hours = Quantity::of('2,5', 'h')->plus(Quantity::of('0.25', 'h'));
$hours->format(); // "2,75 h"

// Eigene Textform ist lesbar (Rundreise über __toString()/format())
Money::of('12.34 EUR', CurrencyCode::Euro)->getAmount();   // "12.34"
Percentage::of('19.00 %')->getNumericValue();              // "19.00"
Quantity::of('2.500 Stk', 'Stk')->getNumericValue();       // "2.500"

// ExchangeRate: eindeutige Kursrichtung, ISO-Zielskala
$rate = ExchangeRate::of(CurrencyCode::Euro, CurrencyCode::SwissFranc, '0.9385');
$rate->convert(Money::of('100.00', CurrencyCode::Euro))->getAmount(); // "93.85"
```

```php
use CommonToolkit\ValueObjects\{DateRange, DateTimeRange, EmailAddress, Iban, PhoneNumber};

// DateRange: Kalendertage, beidseitig inklusiv
$july = DateRange::fromStrings('2026-07-01', '2026-07-31');
$july->calendarDays();                                    // 31
$july->contains(new DateTimeImmutable('2026-07-31'));     // true

// DateTimeRange: halboffen [start, end) — Folgebuchungen überlappen nicht
$morning = DateTimeRange::between(new DateTimeImmutable('08:00'), new DateTimeImmutable('12:00'));

// Sensible Identifikatoren: validiert, maskierbar, kein implizites Leaken
$iban = Iban::of('de89 3704 0044 0532 0130 00');
$iban->formatted(); // "DE89 3704 0044 0532 0130 00"
$iban->masked();    // "DE89XXXXXXXXXXXXXX3000"

EmailAddress::of('Max@EXAMPLE.com')->masked();  // "m**@example.com"
PhoneNumber::of('089 / 12 34 56 78')->getValue(); // "+498912345678" (E.164)
```

```php
use CommonToolkit\ValueObjects\{ByteSize, Duration, Gtin, IpAddress};

// Gtin: EAN/UPC mit Prüfziffer (Längen 8/12/13/14)
$gtin = Gtin::of('4006381-333931');
$gtin->getValue();    // "4006381333931"
$gtin->toGtin14()->getValue();    // "04006381333931" (Prüfziffer bleibt gültig)

// IpAddress: sensibel — kein implizites Leaken, DSGVO-Anonymisierung
$ip = IpAddress::of('192.168.2.77');
$ip->isPrivate();                  // true
$ip->anonymized()->getValue();     // "192.168.2.0" (/24; IPv6: /48)

// ByteSize: exakte Bytes statt float-Umrechnung
ByteSize::parse('1,5 GB')->getBytes();     // 1610612736
ByteSize::ofBytes(1572864)->format();      // "1.5 MB"

// Duration: exakte Sekunden für Zeiterfassung und Salden
$work = Duration::of(8, 30);
$work->toClock();                          // "8:30"
$work->minus(Duration::ofHours(9))->toClock(); // "-0:30"
Duration::fromIso8601('PT8H30M')->equals($work); // true
```

### iCalendar

```php
use CommonToolkit\Entities\ICalendar\Document;
use CommonToolkit\Parsers\ICalendarParser;

$zone = new DateTimeZone('Europe/Berlin');
$document = ICalendarParser::fromString($ics);
foreach ($document->getSeries() as $series) {
    foreach (Document::expand($series, $from, $until, $zone) as $occurrence) {
        $occurrence->getStart();                 // wall-clock kept across DST
        $occurrence->getEvent()->getSummary();   // override (RECURRENCE-ID) if present
    }
}

foreach ($document->getTodos() as $todo) {      // VTODO, gleiche Datumsregeln wie VEVENT
    $todo->getDue($zone);                        // DUE, sonst DTSTART + DURATION
    $todo->dueHasTime();                         // false bei VALUE=DATE
    $todo->isCompleted();                        // STATUS:COMPLETED, ohne STATUS ein COMPLETED-Wert
    $todo->getCompleted();                       // UTC
    $todo->getPercentComplete();                 // 0–100 oder null
    $todo->getPriority();                        // 1 höchste … 9 niedrigste, 0 = nicht festgelegt
    $todo->getClassification();                  // PUBLIC/PRIVATE/CONFIDENTIAL oder null
    $todo->getRelatedTo();                       // UIDs der Eltern (RELTYPE=PARENT)
}
```

Regeln, die nicht richtig aufzulösen wären (`BYWEEKNO`, `BYYEARDAY`, mehrere Uhrzeiten am Tag, unlesbare Teile), weist
`getRecurrenceRule()` mit `InvalidArgumentException` ab. `Document::expand()` liefert dann nur DTSTART, die Termine aus
`RDATE` und die einzeln geänderten; wer das anzeigen will, ruft `getRecurrenceRule()` vorher selbst auf.

`Event` und `Todo` erben von `Component` (UID, SUMMARY, DESCRIPTION, DTSTART, STATUS, PRIORITY, CLASS,
CATEGORIES, RELATED-TO, CREATED, LAST-MODIFIED, SEQUENCE, RRULE, RDATE, EXDATE, RECURRENCE-ID und die Datumslogik).
Verschachtelte Komponenten wie VALARM bleiben außen vor. Outlook selbst exportiert kein VTODO
([MS-STANOICAL V0055](https://learn.microsoft.com/en-us/openspecs/exchange_standards/ms-stanoical/950b6393-abca-4678-a3ce-4bdc4c5a8974));
Aufgaben aus Outlook kommen über Werkzeuge wie Outlook CalDav Synchronizer (DTSTART als Datum, DUE um 23:59:59
mit Windows-Zonennamen, COMPLETED in UTC, PRIORITY 1/5/9).

### mbox-Dateien

```php
use CommonToolkit\Parsers\{EmlMessageParser, MboxReader};

foreach (MboxReader::fromFile('archiv.mbox') as $entry) {   // oder ::fromStream($handle) / ::fromString($bytes)
    if ($entry->isSkipped()) {
        // größer als maxMessageBytes: getNumber(), getOffset() und getSize() melden
        continue;
    }
    $message = EmlMessageParser::fromString((string) $entry->getRaw(), documentName: 'archiv.mbox#' . $entry->getNumber());
    $entry->getEnvelopeSender();   // erstes Wort der Trennzeile, null bei "-" (Thunderbird)
    $entry->getEnvelopeDate();     // Datum der Trennzeile in UTC, null wenn nicht lesbar
}
```

Der Leser streamt (Stücke von höchstens 64 KiB, im Speicher nur die laufende Nachricht). Trennzeile ist eine
Zeile, die mit „From“ und einem Leerzeichen beginnt, am Dateianfang oder nach einer Leerzeile; diese Leerzeile
fehlt im Rohtext. Quoting nach mboxrd: Am Zeilenanfang vor „From“ und Leerzeichen fällt ein `>` weg (`>>From`
wird `>From`). Thunderbird schreibt seit Version 122 so
([Bug 1719121](https://bugzilla.mozilla.org/show_bug.cgi?id=1719121)); bei mboxo-Dateien (mutt, Pythons
`mailbox`, ältere Thunderbird-Versionen) verliert nur eine Zeile, die schon im Original mit `>From` begann, ein
Zeichen. `Content-Length` (mboxcl/mboxcl2, etwa Dovecot) wird bewusst nicht ausgewertet, weil die Kopfzeile vom
Absender stammt. LF und CRLF bleiben erhalten.

Grenzen (Parameter mit Vorgabe): `maxMessageBytes` 50 MiB — größere Nachrichten kommen ohne Rohtext
(`isSkipped()`) und mit Warnung im Log; `maxMessages` 100 000 — darüber wirft der Leser
`DocumentLimitExceededException` (`entries`), nachdem die ersten Nachrichten geliefert sind. Eine Eingabe, die
nicht mit einer Trennzeile beginnt, wirft `MalformedDocumentException`. Meldungen nennen nur Nummer und
Byte-Position.

### Authentication-Results (SPF, DKIM, DMARC)

```php
use CommonToolkit\Parsers\AuthenticationResultsParser;

// Werte aller Kopfzeilen „Authentication-Results“, oben zuerst, ohne den Namen der Kopfzeile
$results = AuthenticationResultsParser::selectTrusted($values, ['mx.example.org']);
$dmarc = $results?->getResult('dmarc');
$dmarc?->getResult();                     // "pass", "fail", "none" … (kleingeschrieben)
$dmarc?->getProperty('header.from');      // "example.com"
$results?->getResult('dkim')?->getMethodVersion();   // 1; andere Versionen ignorieren (RFC 8601 Abschnitt 2.6)

// Microsoft 365 schreibt ohne authserv-id: nur die oberste Kopfzeile, nur auf Wunsch
AuthenticationResultsParser::selectTrusted($values, [], acceptTopmostWithoutAuthservId: true);

// Einzelner Wert; ARC-Authentication-Results mit Instanz i=
$aar = AuthenticationResultsParser::parse('i=1; mx.example.org; dkim=pass header.d=example.com', arc: true);
$aar->getArcInstance();                   // 1
AuthenticationResultsParser::tryParse($value);   // null statt Exception
```

Gelesen wird die Syntax aus RFC 8601 Abschnitt 2.2: authserv-id mit optionaler Version, `none` oder Ergebnisse
`methode[/version]=ergebnis` mit `reason=` und `ptype.property=wert`; Kommentare (auch verschachtelt), Quoted
Strings, Faltung und Leerraum um `=`, `.` und `/`. Unbekannte Methoden und Eigenschaften bleiben erhalten
(`compauth`, `action`). Geduldet wird die Form von Microsoft 365 ohne authserv-id
([Anti-spam message headers](https://learn.microsoft.com/en-us/defender-office-365/message-headers-eop-mdo)),
einschließlich Abschnitten aus nur einem Wort zwischen den Ergebnissen (`; contoso.com;`).

`selectTrusted()` nimmt die erste Kopfzeile von oben, deren authserv-id in der Liste steht (Groß-/Kleinschreibung
egal, IDN als A-Label verglichen), und liest nichts darunter: Kopfzeilen werden oben angefügt (RFC 8601
Abschnitt 4.1), alles unter der eigenen kann der Absender geschrieben haben. Fremde Kopfzeilen darüber werden
übersprungen. Ist eine Kopfzeile auf dem Weg nach unten nicht lesbar oder die gewählte kaputt, liefert die Methode
`null` und warnt im Log, statt eine tiefere zu nehmen; sie wirft nie wegen des Inhalts. Sicher ist die Auswahl
nur, wenn der eigene Eingangsserver fremde Kopfzeilen mit seiner authserv-id entfernt (RFC 8601 Abschnitt 5).

`parse()` wirft `MalformedDocumentException` bei kaputter Syntax oder Kopfversion ≠ 1 und
`DocumentLimitExceededException` über den Grenzen (`MAX_BYTES` 32 KiB, `MAX_RESULTS` 100, `MAX_COMMENT_DEPTH`
32; `selectTrusted()` liest höchstens `MAX_SELECT_HEADERS` = 100 Kopfzeilen). Meldungen nennen nur
Byte-Positionen, nie Adressen oder Domains.

### RSS- und Atom-Feeds

```php
use CommonToolkit\Parsers\FeedParser;

$feed = FeedParser::fromString($xml);              // RSS 2.0, RSS 1.0 (RDF) oder Atom 1.0
$feed->getFormat();                               // Feed::FORMAT_RSS, FORMAT_RDF, FORMAT_ATOM
foreach ($feed->getItems() as $item) {
    $item->getTitle();                            // Klartext, ohne HTML
    $item->getSummary();                          // Klartext, höchstens MAX_SUMMARY_LENGTH Zeichen
    $item->getLink();                             // wie im Feed – Ziel vor dem Abruf selbst prüfen
    $item->getKey();                              // id/guid, sonst Link, sonst Titel – zum Wiedererkennen
    $item->getDate();                             // erschienen, sonst geändert; UTC
}
$feed->isTruncated();                             // mehr als $maxItems Beiträge, Rest fehlt
FeedParser::tryFromString($xml);                  // null statt Exception
```

Grenzen: `$maxBytes` (Vorgabe 2 MiB) wird vor dem Parsen geprüft und wirft `DocumentLimitExceededException`
(`bytes`); `$maxItems` (Vorgabe 200) schneidet ab und setzt `isTruncated()`. Dokumente mit
Entity-Deklarationen, kein XML und andere Wurzeln als `rss`, `feed` oder `RDF` werfen
`MalformedDocumentException`. Geladen wird ohne Netz (`XmlHelper::safeLoadString()`). Titel, Zusammenfassung
und Kategorien laufen durch `StringHelper::htmlToText()` (Skripte und Stile samt Inhalt weg) und werden eine
Zeile; Datumsangaben ohne Jahreszahl gelten als fehlend. Den Abruf (HTTP, Ziel, Weiterleitungen) macht der
Aufrufer.

### Ähnliche Domains (IDN, Verwechslungen)

```php
use CommonToolkit\Enums\DomainSimilarityReason;
use CommonToolkit\Helper\Data\{DomainHelper, DomainSimilarityIndex};

DomainHelper::normalize('Bücher.Example.');            // "xn--bcher-kva.example"
DomainHelper::toUnicode('xn--bcher-kva.example');      // "bücher.example"
DomainHelper::registrableDomain('shop.firma.co.uk');   // "firma.co.uk"
DomainHelper::registrableDomain('x.firma.onmicrosoft.com'); // "firma.onmicrosoft.com" (SHARED_TENANT_SUFFIXES)
DomainHelper::isMixedScript("f\u{0456}rma.example");  // true (kyrillisches і)

$index = new DomainSimilarityIndex(['firma.de', 'kunde.example']);   // Skelette einmal berechnet
$index->check('gartenbau.example')->isSimilar();   // false – ganz anderer Name
$result = $index->check('firma.de.example.net');
$result->getReasons();                 // [DomainSimilarityReason::EmbeddedDomain]
$index->check('mail.firma.de')->isKnown();    // true – gleiche registrierbare Domain, nicht „ähnlich“
$result = $index->check('flrma.de');
$result->getKnownDomain();             // "firma.de"
$result->getDistance();                // 1 (0 = sieht gleich aus)
$index->matches('firma.com');          // alle Treffer, ähnlichster zuerst
```

Gründe (`DomainSimilarityReason`, mehrere möglich): `Confusable` (gleiches Skelett nach
[UTS #39](https://www.unicode.org/reports/tr39/) mit Nicht-ASCII-Zeichen), `AsciiLookalike` (`rn`/`m`, `vv`/`w`,
`0`/`o`, `1`/`l`), `MixedScript`, `Hyphenation`, `EditDistance`, `OtherSuffix` (`firma.com` zu `firma.de`) und
`EmbeddedDomain` (`firma.de.example.net`). Verglichen wird das Hauptlabel der registrierbaren Domain; erlaubt sind
je nach Länge des bekannten Labels 0 (bis drei Zeichen), 1 (bis acht) oder 2 Bearbeitungen (OSA, eine
Vertauschung zählt eins), höchstens `$maxDistance`. Welche Gründe und Abstände gelb oder rot sind, entscheidet die
Anwendung. Die bekannte Domain selbst oder eine Subdomain davon ist nie ähnlich (`isKnown()`).

Bekannte Domains liegen nach dem Aufbau in Hash-Tabellen (Skelett, ohne Bindestriche, registrierbare Domain,
Länge); eine Prüfung vergleicht nur Labels ähnlicher Länge. Gemessen mit PHP 8.5: 10 000 bekannte Domains
rund 0,1 s Aufbau, 7 MB, 0,6 ms je Prüfung; Obergrenze `MAX_KNOWN_DOMAINS` = 100 000. Ungültige bekannte
Domains werden übersprungen und nur gezählt gemeldet. Mehrere Schreibweisen derselben registrierbaren Domain
(`mail.firma.de`, `Firma.de`) zählen einmal; Treffer nennen die erste.

Daten (offline, beim ersten Gebrauch einmal je Prozess gelesen):

- `data/public_suffix_list.dat` — [Public Suffix List](https://publicsuffix.org/list/) unverändert, Stand
  2026-12-18, Mozilla Public License 2.0; ICANN- und private Einträge, Regeln `*.` und `!` wie im
  [Algorithmus](https://publicsuffix.org/list/) beschrieben.
- `data/unicode/confusables.txt` — [Unicode Security Mechanisms 18.0.0](https://www.unicode.org/Public/security/latest/confusables.txt)
  unverändert, Lizenz in `data/unicode/LICENSE.txt` (Unicode License V3).

Aktualisieren: beide Dateien durch die neue Fassung von derselben Adresse ersetzen und die Tests laufen lassen.

### EPC-QR lesen (Girocode)

```php
use CommonToolkit\Exceptions\Parsers\InvalidEpcQrPayloadException;
use CommonToolkit\Parsers\Payment\EpcQrParser;

$payment = EpcQrParser::tryParse($scannedText);   // null bei fremden/kaputten Codes
if ($payment !== null) {
    $payment->getName();          // "Muster GmbH" (UTF-8, gleich welcher Zeichensatz 1–8)
    $payment->getIban();          // "DE02120300000000202051"
    $payment->isIbanValid();      // false bei falscher Prüfziffer — Code wird trotzdem geliefert
    $payment->getAmount();        // "1234.50" (Dezimal-String, kein float) oder null
    $payment->getReference() ?? $payment->getRemittance();
}

try {
    EpcQrParser::parse($scannedText);
} catch (InvalidEpcQrPayloadException $e) {
    $e->getField();               // z. B. InvalidEpcQrPayloadException::FIELD_AMOUNT
}
```

Grenzen wie beim `EpcQrBuilder` (dessen öffentliche Konstanten beide nutzen): 7–12 Zeilen, höchstens
331 Byte, LF oder CRLF (ein Zeilenumbruch am Ende wird toleriert), Feldlängen, Betrag `EUR0.01`–`EUR999999999.99`,
Referenz *oder* Verwendungszweck; Version 001 verlangt die BIC.

### Outlook-Nachrichten (.msg)

```php
use CommonToolkit\Parsers\OutlookMessageParser;

$message = OutlookMessageParser::fromFile('anfrage.msg');   // oder ::fromString($bytes, documentName: 'anfrage.msg')
$message->getFrom()?->getAddress();      // SMTP bevorzugt, auch bei Exchange-Absendern
$message->getTo();                       // list<Recipient> (Name, Adresse, RecipientType)
$message->getDate();                     // UTC, Sendezeit (sonst Date-Kopfzeile, sonst Zustellzeit)
$message->getTextBody();
$message->getHtmlBody();                 // auch binär gespeichertes HTML, mit Codepage
foreach ($message->getAttachments() as $attachment) {
    if ($attachment->isMessage()) {
        $attachment->getMessage();       // eingebettete Nachricht, bereits gelesen
    } else {
        $attachment->getFilename();      // langer vor kurzem Namen
        $attachment->getContent();
        $attachment->isInline();         // Logo/Signaturbild im HTML
    }
}
```

Grenzen (Parameter mit Vorgabe): `maxFileBytes` 50 MiB, `maxAttachments` 100 und `maxAttachmentBytes` 50 MiB
über alle Ebenen, `maxDepth` 2 für eingebettete Nachrichten. Überschreitung wirft
`DocumentLimitExceededException` (`getKind()`: `bytes`, `entries`, `depth`), eine beschädigte Datei
`MalformedDocumentException` — nie Warnungen oder Endlosschleifen (Zyklen in Sektorketten und im Verzeichnis,
Verweise außerhalb der Datei, doppelt belegte Sektoren). Ein RTF-komprimierter Körper wird nicht gewandelt
(`hasRtfBody()`).

### Internet-Nachrichten (.eml)

```php
use CommonToolkit\Parsers\EmlMessageParser;

$message = EmlMessageParser::fromFile('anfrage.eml');   // oder ::fromString($bytes, documentName: 'anfrage.eml')
$message->getFrom()?->getAddress();      // erste Adresse der From-Kopfzeile
$message->getTo();                       // list<Recipient>, Gruppen aufgelöst
$message->getDate();                     // Date-Kopfzeile in UTC
$message->getTextBody();                 // UTF-8, aus dem Zeichensatz des Teils gewandelt
$message->getHtmlBody();
$message->getAttachments();              // wie beim .msg, eingebettete Nachrichten bereits gelesen

EmlMessageParser::assertStructure($bytes);   // billige Prüfung beim Hochladen, dekodiert nichts
```

Dieselbe `Message` wie beim `.msg`, reines PHP ohne ext-imap. Kopfzeilen nach RFC 2047 (ein Zeichen, das der
Absender über zwei kodierte Wörter verteilt hat, bleibt ganz), Parameter nach RFC 2231, base64 und
quoted-printable; Texte ohne oder mit unbekanntem Zeichensatz gelten als UTF-8, sonst als Windows-1252. Körper
sind `text/plain`- und `text/html`-Teile ohne Dateinamen; alles andere ist Anhang.

Der Leser arbeitet linear über Positionen im Eingabetext. Grenzen wie beim `.msg` (`maxFileBytes`,
`maxAttachments`, `maxAttachmentBytes`, `maxDepth`), dazu feste Grenzen für den Aufbau: Kopfbereich je Teil
128 KiB und zusammen 1 MiB, MIME-Teile (das Vierfache von `maxAttachments`, mindestens 50), acht Ebenen
multipart. Überschreitung wirft `DocumentLimitExceededException` (`getKind()`: `bytes`, `entries`, `depth`,
`structure`), eine Eingabe ohne Mail-Kopfzeile `MalformedDocumentException`.

### CSV Processing

```php
use CommonToolkit\Builders\CSVDocumentBuilder;
use CommonToolkit\Entities\CSV\{DataLine, HeaderLine};

$document = (new CSVDocumentBuilder(';', '"'))
    ->setHeader(new HeaderLine(['Name', 'Amount', 'Date'], ';', '"'))
    ->addRow(new DataLine(['Max Mustermann', '1000.00', '2025-01-15'], ';', '"'))
    ->addRow(new DataLine(['John Doe', '2500.00', '2025-01-16'], ';', '"'))
    ->build();

echo $document->toString();
```

Ein gelesenes Feld nennt seinen Inhalt mit `getDecodedValue()`, seine Schreibweise in der Datei mit `getValue()`;
`Document::toAssoc()` liefert den Inhalt.

### Bank Validation

```php
use CommonToolkit\Helper\Data\BankHelper;

// IBAN Validation (Aufbau und Prüfziffer, MOD 97-10)
$isValid = BankHelper::checkIBAN('DE89370400440532013000'); // true
$isValid = BankHelper::validateIBAN('DE89370400440532013000', strict: true); // dasselbe, null-tolerant

// BIC Validation (Aufbau und Ländercode)
$isValid = BankHelper::isBIC('COBADEFFXXX'); // true

// Get Bank Name by BLZ
$bankName = BankHelper::bankNameFromBLZ('37040044'); // "Commerzbank"
```

### Creditor Reference (RF, ISO 11649)

```php
use CommonToolkit\Helper\Data\CreditorReferenceHelper;

CreditorReferenceHelper::create('539007547034');          // "RF18539007547034"
CreditorReferenceHelper::format('RF18539007547034');      // "RF18 5390 0754 7034"
CreditorReferenceHelper::isValid('RF18 5390 0754 7034');  // true
CreditorReferenceHelper::extract('Zahlung RF18 5390 0754 7034'); // ["RF18539007547034"]
```

### Check Digits (ISO/IEC 7064 MOD 97-10)

```php
use CommonToolkit\Helper\Data\CheckDigitHelper;

// Prüfziffern stehen am Ende der Folge; IBAN, RF und Gläubiger-ID stellen vorher um.
CheckDigitHelper::mod97CheckDigits('040110001234512345');   // "06" (Leitweg-ID 04011000-1234512345-06)
CheckDigitHelper::mod97CheckDigits('370400440532013000DE'); // "89" (IBAN DE89 3704 0044 0532 0130 00)
CheckDigitHelper::isValidMod97('370400440532013000DE89');   // true
CheckDigitHelper::mod97Remainder('370400440532013000DE89'); // 1
CheckDigitHelper::isValidMod97('0401-1000');                // false (nur 0-9, A-Z)
CheckDigitHelper::mod97CheckDigits('');                     // InvalidArgumentException
```

### CEF Lines (SIEM)

```php
use CommonToolkit\Generators\CEF\CEFGenerator;

CEFGenerator::line('Acme', 'App', '1.0', 'auth.failed', 'Login failed', 5, ['src' => '203.0.113.7']);
// "CEF:0|Acme|App|1.0|auth.failed|Login failed|5|src=203.0.113.7"
```

### Bankleitzahl-/BIC-Daten (BLZ/BIC data)

Die Bundesbank-Datendateien werden **mit dem Paket ausgeliefert**, daher funktionieren
`BankHelper::bicFromIBAN()`, `bicFromBLZ()`, `blzFromBIC()` und `checkBIC()` **out-of-the-box
auch offline** – ohne vorherigen Online-Lauf:

- `data/blz-aktuell-txt-data.txt` (Bankleitzahlen, ~2,3 MB)
- `data/verzeichnis-der-erreichbaren-zahlungsdienstleister-data.csv` (BIC-Verzeichnis)

Bei Ablauf (`expiry_days` in `config/helper.json`, Default 365 Tage) werden die Daten beim
nächsten Zugriff **online von bundesbank.de aktualisiert**. Schlägt die Aktualisierung fehl
(z.B. offline), wird die vorhandene – ggf. veraltete, aber gültige – ausgelieferte Datei
weiterverwendet (Stale-Fallback) statt leerer Ergebnisse.

Den Netzzugriff kannst du programmatisch steuern:

```php
use CommonToolkit\Helper\Data\BankHelper;

// Online-Aktualisierung hart abschalten -> garantiert offline (nur ausgelieferte Datei)
BankHelper::setNetworkEnabled(false);

$bic = BankHelper::bicFromBLZ('10040000'); // "COBADEBBXXX" – kein Netzabruf

// Effektiven Schalter abfragen (Override > config network_enabled > Default true)
BankHelper::isNetworkEnabled(); // false

// Zurück auf Config-Default; clearCache() setzt den Override ebenfalls zurück
BankHelper::setNetworkEnabled(null);
BankHelper::clearCache();
```

**Manuelles Aktualisieren:** Die beiden Dateien in `data/` können jederzeit durch die
aktuellen Versionen von bundesbank.de ersetzt werden (URLs in `config/helper.json` unter
`Bundesbank.resourceurl` bzw. `Zahlungsdienstleister.resourceurl`). Nach dem Ersetzen
`BankHelper::clearCache()` aufrufen, falls der Prozess weiterläuft.

### MIME-Typ ohne Datei (Byte-basiert)

`File::mimeType()` braucht einen Pfad. Liegt der Inhalt nur im Speicher (Upload,
HTTP-Antwort, entpackter Archiv-Eintrag), erkennt `File::mimeTypeFromContent()`
den Typ direkt aus den Bytes – gleiche Rückgabe-Semantik (`string|false`):

```php
use CommonToolkit\Helper\FileSystem\File;

$bytes = $request->getContent();

$mimeType = File::mimeTypeFromContent($bytes);   // "application/pdf" | false (leerer Inhalt)
$encoding = File::mimeEncodingFromContent($bytes); // "us-ascii" | "utf-8" | "binary" | false
$extension = File::extensionForMimeType($mimeType ?: ''); // "pdf"
```

Erkannt wird primär über `finfo::buffer()`. Fehlt `ext-fileinfo` oder liefert es
kein belastbares Ergebnis (`application/x-empty`, `application/octet-stream`),
greift `File::mimeTypeFromMagicBytes()` – eine deterministische
Magic-Bytes-Tabelle (PDF, PNG, JPEG, GIF, ZIP, TIFF, GZIP, BMP, RIFF/WebP)
plus Inhaltsheuristik für XML, HTML, JSON und Text. Meldet finfo `text/plain`,
verfeinert dieselbe Heuristik auf `text/xml`, `application/json` oder
`text/html` – finfo kennt XML nur am `<?xml`-Prolog, UBL/CII-Rechnungen kommen
auch ohne. Unbekannter Binärinhalt ergibt `application/octet-stream`, ein
leerer String `false`.

### Data-URLs (Bilder aus dem Browser)

Eine Zeichenfläche oder ein eingefügter Screenshot kommt als
`data:image/png;base64,…` beim Server an – also als Eingabe vom Client.
`DataUrlHelper::decode()` dekodiert streng, begrenzt die Größe und prüft den Typ
am **Inhalt**, nicht an der Angabe in der URL:

```php
use CommonToolkit\Helper\Data\DataUrlHelper;

$png = DataUrlHelper::decode($request->input('signature'), ['image/png'], 1_000_000);
if ($png === false) {
    // ungültig, zu groß, kein PNG oder Angabe passt nicht zum Inhalt
}

DataUrlHelper::parse('data:text/html;charset=utf-8,<b>x</b>');
// ['mime_type' => 'text/html', 'base64' => false, 'data' => '<b>x</b>']

DataUrlHelper::encode($bytes); // "data:image/png;base64,…" (Typ am Inhalt erkannt)
```

Reines Base64 ohne `data:`-Präfix wird ebenfalls angenommen. Die Fehlermeldung
bleibt Sache des Aufrufers: `decode()` liefert `false` statt einer Exception.

### Currency Formatting

```php
use CommonToolkit\Helper\Data\CurrencyHelper;
use CommonToolkit\Enums\CurrencyCode;

$formatted = CurrencyHelper::format(1234.56, CurrencyCode::Euro, 'de_DE'); // "1.234,56 €" (ohne Locale: Locale::getDefault())
```

### Enum Usage

```php
use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\Enums\CountryCode;
use CommonToolkit\Enums\CreditDebit;

// Currency from Symbol
$currency = CurrencyCode::fromSymbol('€'); // CurrencyCode::Euro

// Country from Code
$country = CountryCode::fromStringValue('DE'); // CountryCode::Germany

// Credit/Debit from MT940 Code
$creditDebit = CreditDebit::fromMt940Code('C'); // CreditDebit::CREDIT
```

### Configured Helper mit CommandBuilder

Das Toolkit nutzt den `CommandBuilder` aus dem `php-config-toolkit` für elegantes Command-Building mit externen Tools:

```php
use CommonToolkit\Helper\FileSystem\FileTypes\PdfFile;

// PDF-Metadaten abrufen (nutzt intern pdfinfo)
$metadata = PdfFile::getMetaData('/path/to/document.pdf');
echo $metadata['Title'];
echo $metadata['Pages'];

// Prüfen ob PDF verschlüsselt ist
if (PdfFile::isEncrypted('/path/to/document.pdf')) {
    // PDF entschlüsseln
    PdfFile::decrypt('/path/to/encrypted.pdf', '/path/to/decrypted.pdf', 'password');
}

// PDF validieren
if (PdfFile::isValid('/path/to/document.pdf')) {
    echo "PDF ist gültig!";
}
```

### Eigene Helper mit Executable-Konfiguration

Erstelle eigene Helper-Klassen die externe Tools nutzen:

```php
use CommonToolkit\Contracts\Abstracts\ConfiguredHelperAbstract;
use CommonToolkit\Helper\Shell;

class MyImageHelper extends ConfiguredHelperAbstract {
    protected const CONFIG_FILE = __DIR__ . '/../config/image_executables.json';

    public static function convertToJpeg(string $input, string $output): bool {
        $command = self::getConfiguredCommand('convert', [
            '[INPUT]' => $input,
            '[OUTPUT]' => $output
        ]);
        
        if ($command === null) {
            return false;
        }
        
        return Shell::executeShellCommand($command);
    }
    
    public static function isToolAvailable(string $toolName): bool {
        return self::isExecutableAvailable($toolName);
    }
}
```

Mit passender Konfigurationsdatei (`config/image_executables.json`):

```json
{
  "shellExecutables": {
    "convert": {
      "path": "convert",
      "required": false,
      "description": "ImageMagick Converter",
      "package": "imagemagick",
      "arguments": ["[INPUT]", "-quality", "85", "[OUTPUT]"]
    }
  }
}
```

---

## Executable Configuration

Das Toolkit nutzt JSON-Konfigurationsdateien für externe Tools. Die Konfiguration ermöglicht:

- **Platzhalter-Ersetzung**: `[INPUT]`, `[OUTPUT]` werden zur Laufzeit ersetzt
- **Pfad-Validierung**: Automatische Prüfung ob Tools installiert sind
- **Cross-Platform**: Unterschiedliche Pfade für Windows/Linux möglich
- **Zentrale Verwaltung**: Alle Tool-Konfigurationen an einem Ort

### Verfügbare Methoden in ConfiguredHelperAbstract

| Methode | Beschreibung |
| ------- | ------------ |
| `getConfiguredCommand($name, $params)` | Baut einen Shell-Befehl mit Platzhalter-Ersetzung |
| `getConfiguredArgv($name, $params)` | Liefert Programm und Argumente als Liste fuer `Shell::run()`/`Shell::execute()` (ohne Shell, mit Zeitgrenze) |
| `getConfiguredJavaCommand($name, $params)` | Baut einen Java-Befehl (java -jar ...) |
| `isExecutableAvailable($name)` | Prüft ob ein Tool verfügbar ist |
| `getExecutablePath($name)` | Gibt den konfigurierten Pfad zurück |
| `getResolvedExecutableConfig($name, $params)` | Gibt die vollständige Tool-Konfiguration zurück |

---

## Zeitgrenze für externe Programme

Jeder Prozessaufruf über `Shell` hat eine Zeitgrenze. `executeShellCommand()`, `executeShell()` und
`executeParallel()` nehmen sie als letzten Parameter `$timeout` (Sekunden); ohne Angabe gilt
`Shell::DEFAULT_TIMEOUT` (180 s). Für kurze Proben (pdfinfo, identify, file) gibt es `Shell::TIMEOUT_PROBE` (30 s).
Seit 2.10 gilt das auch für `run()` und `execute()`: `null` heißt dort ebenfalls Standard-Zeitgrenze, nicht mehr
„unbegrenzt“.

```php
use CommonToolkit\Helper\Shell;

Shell::executeShellCommand($command, $output, $code);                                   // höchstens 180 s
Shell::executeShellCommand($command, $output, $code, timeout: Shell::TIMEOUT_PROBE);    // höchstens 30 s
Shell::setDefaultTimeout(3600.0);   // prozessweit, z. B. im Worker für lange OCR-Läufe; null = wieder 180 s
```

Nach Ablauf liefert der Aufruf `false`, `$code` ist `Shell::EXIT_TIMEOUT` (124), die letzte Zeile von `$output`
lautet `Zeitgrenze N s ueberschritten`; mit `$throwException` gibt es eine Exception. Eine Einstellung
„unbegrenzt“ gibt es für diese Wege bewusst nicht — wer länger braucht, gibt eine große Zahl an.
`Shell::getDefaultTimeout()` liefert den gerade geltenden Standard.

Wächst die Arbeit mit der Eingabe, liefert `Shell::scaledTimeout()` eine Frist: Grundwert plus Zuschlag je Einheit
(MB, Sekunde Medienlänge, Zeichen, Seite), höchstens `Shell::MAX_SCALED_TIMEOUT` (4 h) und nie unter der
Standard-Zeitgrenze — wer die prozessweit hochsetzt, hebt damit auch die skalierten Fristen an:

```php
$timeout = Shell::scaledTimeout($megabytes, perUnit: 10.0);               // 180 s + 10 s je MB
$timeout = Shell::scaledTimeout($pages, perUnit: 60.0, base: 300.0);      // 300 s + 60 s je Seite
```

Die Helper des Pakets nutzen das, wenn der Aufrufer keine Zeitgrenze angibt: `MediaHelper` nach der Medienlänge
(`MediaHelper::mediaTimeout()`, eine kurze Probe vorab; Whisper mit eigenem Faktor und 600 s Anlauf), die
Sprachsynthese nach der Textlänge, `OfficeHelper` nach der Dateigröße (`OfficeHelper::convertTimeout()`: 300 s +
60 s je MB), chardet nach der Dateigröße; FFmpeg-Proben (`getAudioInfo()`/`getVideoInfo()`) bekommen
`Shell::TIMEOUT_PROBE`.

Warnungen, Fehler und Exceptions nennen nur den Programmnamen, nie die Befehlszeile — sie trägt Pfade und Inhalte,
und Anwendungen reichen Exception-Meldungen oft bis zum Kunden durch. Bei unerwartetem Exit-Code lautet die
Warnung z. B. `pdftotext endete mit Exit-Code 1 (erwartet 0)`; die Exception (`$throwException`) hängt die letzten
fünf Ausgabezeilen an (je Zeile höchstens 300 Zeichen). Startet ein Programm nicht, nennt die Meldung nur den Grund.
Die ganze Befehlszeile steht im DEBUG-Log.

Programme, deren Exit-Code ein fachliches Urteil ist (Validatoren: 0 = angenommen, 1 = abgelehnt), ruft man mit
`expectedResultCode: null` auf: der Exit-Code wird dann nicht bewertet, es gibt weder Warnung noch Exception,
`$resultCode` trägt den Wert und `executeShell()` liefert die Ausgabe. Zeitüberschreitung und Startfehler bleiben
Fehler. `Java::execute()` und `Java::executeClass()` reichen den Parameter durch.

```php
$output = [];
$code = 0;
Shell::executeShellCommand($command, $output, $code, expectedResultCode: null); // true, $code = 1 bei Ablehnung
$report = Java::execute($validatorJar, $arguments, expectedResultCode: null);    // Ausgabe auch bei Exit 1
```

Für unabhängige Arbeit je Datei oder Seite (z. B. OCR je Seite) startet `executeParallel()` mehrere Befehle
nebenläufig, jeden mit eigener Zeitgrenze:

```php
$codes = Shell::executeParallel(['s1' => $cmd1, 's2' => $cmd2], maxParallel: 4, timeout: 120.0);
// ['s1' => 0, 's2' => Shell::EXIT_TIMEOUT]
```

Zurück kommt der Exit-Code je Schlüssel (`Shell::EXIT_TIMEOUT` bei Zeitüberschreitung, `-1`, wenn ein Befehl
nicht startet); die Ausgaben werden verworfen, Ergebnisse gehören in Dateien. Ohne `maxParallel` gilt die
Kernzahl, höchstens 16.

Unter Linux läuft der Befehl dazu unter GNU `timeout` (coreutils) in einer eigenen Prozessgruppe: Beim Abbruch
endet der **ganze Prozessbaum** (Pipelines wie `a | b`, Kinder von `sh -c`), nach einer Nachfrist von höchstens
5 s auch Prozesse, die SIGTERM ignorieren — und zwar auch dann, wenn der aufrufende PHP-Prozess vorher stirbt
(FPM-`request_terminate_timeout`, `kill -9`). Die Gruppe bleibt in der Sitzung des Aufrufers: Wer einen Job in
einer eigenen Sitzung startet (`setsid`), beendet mit `pkill -s <sid>` auch alle seine Werkzeuge. Ohne GNU
`timeout` (z. B. macOS, BusyBox) greift die Zeitgrenze weiterhin, beendet aber nur den direkten Kindprozess;
unter Windows beendet Symfony Process den Baum (`taskkill /T`).

`Shell::run()`/`Shell::execute()` (Argumentliste ohne Shell) behalten ihre Signatur (`run()` mit 60 s als Vorgabe,
`execute()` mit `null` = Standard-Zeitgrenze); auch dort endet beim Abbruch der ganze Baum. Die Umgebung des
PHP-Prozesses gilt auf allen Wegen samt `putenv()`-Änderungen, wie bei `exec()`.

### PHPStan-Regel: Prozesse nur über `Shell`

`exec()`, `shell_exec()`, `system()`, `passthru()`, `popen()`, `proc_open()`, `pcntl_exec()`, der
Backtick-Operator und Symfony Process außerhalb von `CommonToolkit\Helper\Shell` umgehen die Zeitgrenze. Die
mitgelieferte Regel meldet sie (Kennung `commonToolkit.processCall`):

```neon
includes:
    - vendor/dschuppelius/php-common-toolkit/phpstan-rules.neon

parameters:
    processCallAllowedClasses:      # optional: eigene Prozess-Wrapper zusätzlich erlauben
        - App\Helper\MeinWrapper
```

Dynamische Aufrufe (`$f = 'exec'; $f()`) erkennt die Regel nicht.

### PHPStan-Regel: Helfer statt roher PHP-Funktionen

Eine zweite Regel meldet PHP-Funktionen, für die das Toolkit einen Helfer hat, und nennt ihn (Kennung
`commonToolkit.preferHelper`): Dateien und Ordner (`is_file`, `file_get_contents`, `glob`, `tempnam` …),
`number_format`, `json_encode`/`json_decode`, `filter_var` mit IP, E-Mail oder URL, `pathinfo` mit
`PATHINFO_EXTENSION`. Sie ist nicht Teil von `phpstan-rules.neon`, ein Projekt schaltet sie eigens ein:

```neon
includes:
    - vendor/dschuppelius/php-common-toolkit/phpstan-helper-rules.neon

parameters:
    toolkitHelperIgnoredFunctions:      # optional: Funktionen, die erlaubt bleiben
        - json_encode
    toolkitHelperAllowedClasses:        # optional: Klassen, in denen alles erlaubt ist
        - App\Skript\OhneVendor
```

Vorhandene Stellen nimmt die Baseline von PHPStan auf (`vendor/bin/phpstan analyse --generate-baseline`). Lesen
aus `php://stdin` oder `php://input` meldet die Regel nicht.

### Passwörter für qpdf (`PdfFile`)

`PdfFile::decrypt()`, `encrypt()` und `getMetaData($datei, $passwort)` geben Passwörter nie auf der Befehlszeile
weiter (dort stünden sie für jeden lokalen Nutzer lesbar in der Prozessliste), sondern über eine qpdf-Argumentdatei
(`@datei`, Rechte 0600, privater Temp-Ordner, sofort gelöscht; qpdf ≥ 7.0). pdfinfo kennt nur `-opw`/`-upw` —
geschützte Metadaten liest `getMetaData()` deshalb aus einer mit qpdf entschlüsselten Kopie im selben privaten
Ordner (`Encrypted` ist dann `yes`).

Ab Ubuntu 26.04 schränkt ein AppArmor-Profil qpdf ein: Es liest und schreibt nur Dateien mit der Endung `.pdf`,
`.json` oder `.qdf` und nur im Home-Verzeichnis, unter `/tmp`, `/var/tmp`, `/mnt` und `/media`. Liegen Ein- oder
Ausgabe woanders, etwa unter `/var/www`, scheitern `encrypt()` und `decrypt()`. Abhilfe ist eine Kopie im Temp-Ordner
oder eine Regel in `/etc/apparmor.d/local/qpdf`.

---

## Externe Programme und nicht vertrauenswürdige Dateien

`MediaHelper`, `OfficeHelper`, `ImageCropHelper` und `TifFile` reichen Dateien des Aufrufers an FFmpeg,
LibreOffice und ImageMagick weiter. Diese Programme folgen von sich aus Verweisen im Dateiinhalt. Stammt die
Datei von Dritten (Upload), kann sie den Rechner so eine eigene Datei lesen oder eine ausgehende Anfrage
stellen lassen. Die Helper begrenzen das wie folgt:

### FFmpeg (`MediaHelper`)

`convert()`, `getAudioInfo()` und `getVideoInfo()` starten FFmpeg mit `-protocol_whitelist file,pipe` vor `-i`.
Die Eingabe ist damit eine lokale Datei: eine präparierte Playlist oder ein Container mit Verweisen öffnet weder
Netz- noch Fremdprotokolle (http, tcp, concat, subfile, crypto, data …), und eine Netzadresse als `$input` wird
abgelehnt. Wer `ffmpeg-info` in einer eigenen Konfiguration überschreibt, bekommt die Grenze trotzdem (eine
eigene `-protocol_whitelist` bleibt stehen).

`transcribeWhisper()` gibt Whisper nie die Quelle selbst, sondern eine WAV aus dem eigenen, begrenzten FFmpeg (Whispers
FFmpeg kennt die Grenze nicht). Der erkannte Text steht nur im Rückgabewert: Whisper läuft mit `--verbose False`, und
Fehlerzeilen nennen nur das Ende seines Fehlerkanals.

### LibreOffice (`OfficeHelper`)

Jeder Aufruf startet mit einem eigenen Profil, das die Einträge aus `config/libreoffice/registrymodifications.xcu`
trägt, und mit `--norestore --nolockcheck --nodefault`:

- Verknüpfte Inhalte (Bilder, Abschnitte, Tabellen, OLE) aus dem Dokument werden nicht geladen, es gibt keine
  vertrauenswürdigen Orte, Verknüpfungen werden nie aktualisiert.
- Makros sind abgeschaltet, die Inhaltsanbieter für Netzadressen (http/https/WebDAV, CMIS, GIO) entfernt.

Folge für die Ausgabe: **verknüpfte** Inhalte fehlen, eingebettete bleiben. Ohne die mitgelieferte Datei startet
kein Aufruf (`convert()` liefert `false`). Den Netzwerk-Egress des Prozesses selbst kann ein Profil nicht
sperren — das gehört in den Betrieb (z. B. systemd `IPAddressDeny=`).

### ImageMagick (`ImageCropHelper`, `TifFile`)

ImageMagick wählt den Coder aus Inhalt und Endung der Datei. Eine Datei mit Bild-Endung kann so als Zeichen-,
Skript- oder Dokumentformat gelesen werden (SVG/MVG mit Verweisen auf andere Dateien, PostScript über
Ghostscript). Zwei Maßnahmen gehören zusammen:

**1. Coder festnageln.** Die `crop*`-Methoden und `getImageDimensions()` nehmen als letzten Parameter den Coder
der Eingabe (`"png"` oder `"png:"`); ImageMagick liest die Datei dann ausschließlich als dieses Format. Der
Coder kommt aus dem **geprüften Typ** der Datei, nicht aus ihrem Namen:

```php
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\Helper\FileSystem\FileTypes\ImageCropHelper;

$coder = match (File::mimeType($upload)) {
    'image/png' => 'png',
    'image/jpeg' => 'jpeg',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'image/tiff' => 'tiff',
    default => null,
};
if ($coder === null) {
    throw new RuntimeException('Kein unterstütztes Rasterbild');
}

ImageCropHelper::cropUpperHalf($upload, $target, $coder);
```

Ohne den Parameter bleibt das Verhalten wie bisher (ImageMagick wählt selbst) — das ist nur für Dateien aus
eigener Quelle gedacht. `TifFile::repair()` setzt den Coder selbst (`jpeg:` bzw. `tiff:`), weil die Methode den
MIME-Typ ohnehin prüft.

**2. Restriktive `policy.xml`.** Der Coder schützt nur die Eingabe selbst. Was ImageMagick darüber hinaus darf
(Fremdprogramme starten, Netzadressen abrufen, Dateien per `@datei` oder `text:` lesen), regelt die Policy.
Eine eigene Datei in einem eigenen Ordner ablegen und den Ordner vor dem Aufruf über `MAGICK_CONFIGURE_PATH`
bekannt machen — die Helper starten ImageMagick über die Shell, die Umgebung des PHP-Prozesses gilt also:

```xml
<policymap>
  <policy domain="path" rights="none" pattern="@*"/>
  <policy domain="delegate" rights="none" pattern="*"/>
  <policy domain="coder" rights="none" pattern="{URL,HTTP,HTTPS,FTP,FILE,EPHEMERAL,MSL,SCRIPT,TEXT,LABEL,CAPTION,PANGO}"/>
</policymap>
```

```php
putenv('MAGICK_CONFIGURE_PATH=/pfad/zum/ordner/mit/policy.xml');
ImageCropHelper::cropUpperHalf($upload, $target, $coder);
```

ImageMagick liest diese Datei zusätzlich zur `policy.xml` des Systems; gibt die System-Policy einen dieser Coder
ausdrücklich frei, gewinnt sie. Prüfen: `MAGICK_CONFIGURE_PATH=/pfad/zum/ordner convert -list policy`.

---

## License

This project is licensed under the **MIT License**.

Bundled third-party data keeps its own licence: `data/public_suffix_list.dat` (Public Suffix List, Mozilla
Public License 2.0, unmodified) and `data/unicode/confusables.txt` (Unicode, Unicode License V3, see
`data/unicode/LICENSE.txt`).

**Daniel Joerg Schuppelius**
📧 <info@schuppelius.org>

## Versions

### 2.33.1

- **Fehler behoben:** Ein mit `setLogger()` an einer Klasse aus `HelperAbstract` (`File`, `Shell`, `CsvFile` …)
  gesetzter Logger überlebte `LoggerRegistry::resetLogger()` und nahm danach weiter die Meldungen dieser Klassen an.
  Verlangt `php-error-toolkit` 2.12.

### 2.33.0

- **Fehler behoben:** `Document::expand()` übernimmt die Zusatztermine einer Serie (`RDATE`, auch als `VALUE=PERIOD` mit
  eigenem Ende); bisher fehlten sie ohne Hinweis. Eine Serie kann auch nur aus `RDATE` bestehen, ohne `RRULE`. Neu:
  `Component::getRecurrenceDates()`.
- **Fehler behoben:** `XmlHelper::xmlToArray()` endete mit einem `TypeError`, wenn das Wurzelelement Text enthielt, und
  verwarf bei Mischinhalt alle Unterelemente, CDATA immer. Text neben Unterelementen oder Attributen und der Text der
  Wurzel stehen unter `_value`.

### 2.32.0

**Zahlen, Geld und Datum**

- **Verhaltensänderung:** Nicht lesbare Operanden (`''`, `1,50`, `19 %`) zählen in `Money` und in `roundPrecise()`,
  `absPrecise()`, `isZeroPrecise()`, `allocate()` usw. nicht mehr als 0, sondern werfen (`InvalidArgumentException` bzw.
  `ValueError`). Fremde Texte vorher mit `NumberHelper::normalizeDecimalStringOrNull()` lesen.
- **Fehler behoben:** `Money::allocate()` gibt einem Anteil mit Verhältnis 0 keinen Restcent und rechnet auch jenseits
  von `int` genau; `getMinorAmount()` wirft dort eine `OverflowException`. `Decimal` und `Money` lesen ein `S` oder `H`
  hinter der Zahl nicht mehr als Soll/Haben.
- **Fehler behoben:** `CurrencyHelper::usToDe()` und `deToUs()` verfälschten drei Nachkommastellen um den Faktor 1000.
- **Fehler behoben:** `DateHelper::diffIn()` rechnet rückwärts richtig, `addToDate()` läuft nicht mehr in den
  Folgemonat über. **Verhaltensänderung:** `getGermanHolidays()` führt Fronleichnam nicht mehr (kein bundesweiter
  Feiertag), Feiertage stehen auf 00:00. `DateRange` und `DateTimeRange` lehnen relative und überlaufende Angaben ab.

**Kennungen und Stammdaten**

- **Fehler behoben:** Die Prüfungen für BLZ, Konto, BIC, E.164, PLZ, CVV und Gläubiger-ID ließen einen Zeilenumbruch am
  Ende zu; EAN, GLN, D-U-N-S und LEI ließen beliebigen Begleittext zu. Abgelaufene Karten (`01/25`) galten als gültig.
- `CompanyIdHelper::isWIdNr()` nimmt das Unterscheidungsmerkmal an (`DE123456789-00001`), `EmailHelper::isEmail()`
  Umlaut-Domains, `CreditorIdHelper::validateCreditorId()` die gruppierte Schreibweise.
- **Verhaltensänderung:** `TaxNumberHelper::toUnifiedFormat()` folgt dem ELSTER-Schema; `isIdNr()` verlangt genau eine
  mehrfache Ziffer. `BankHelper::generateGermanIBAN()` lehnt unvollständige BLZ und leere Konten ab.
- SEPA-Raum um Albanien, Moldau, Montenegro, Nordmazedonien und Serbien ergänzt, Eurozone um Bulgarien.
  `PostalCodeHelper::getGermanState()` ordnet nach dem Gemeindeverzeichnis (Stand 30.09.2026) zu, ohne Zuordnung `null`.

**Texte, URLs und Orte**

- **Fehler behoben:** `WebLinkHelper::addQueryParams()`, `removeQueryParams()` und `normalize()` lassen vorhandene
  Parameter unverändert; neue stehen vor dem Fragment. `resolveRelative()` folgt RFC 3986, `getDomain()` der Public
  Suffix List, `encode()` kodiert nicht mehr doppelt, `extractUrls()` behält `…/Foo_(Bar)`.
- **Verhaltensänderung:** `GeocodingHelper` schreibt keine Datei mehr in das gemeinsame Temp-Verzeichnis. Wer den Cache
  behalten will, nennt mit `cache_file` einen Pfad, in den nur der eigene Nutzer schreibt.
- **Verhaltensänderung:** `JsonHelper::maskSensitiveData()` ersetzt ungültiges JSON ganz durch die Maske; ohne eigene
  Feldliste gelten die Schlüssel aus `JsonHelper::SENSITIVE_FIELDS` (auch `access_token`, `api_key`, `authorization`).
- `StringHelper::truncate()` bleibt immer in der Höchstlänge; `parseToTypedValue()` belässt `+49…` als Text.

**XLSX schreiben**

- **Fehler behoben:** Datumszellen enthalten die Ortszeit des Werts. Bisher zählte `XLSXGenerator` in der
  PHP-Standardzone: 00:30 Uhr in Berlin wurde bei Vorgabe UTC zum Vortag. XLSX kennt keine Zone; `XLSXDocumentParser`
  liefert dieselbe Ortszeit in der Standardzone. Uhrzeiten stehen mit voller Genauigkeit in der Zelle, `created` und
  `modified` in UTC.
- **Fehler behoben:** Steuerzeichen, ungültiges UTF-8, `NAN` und `INF` machten die Mappe unlesbar. Zeichen, die XML
  nicht kennt, stehen als `_xHHHH_` und werden beim Lesen aufgelöst, ungültige Bytes als U+FFFD (mit Warnung im
  Protokoll), Zahlen ohne Wert als `#NUM!`. Leerraum am Rand eines Textes bleibt in Excel erhalten.
- **Verhaltensänderung:** Blattnamen, mit denen Excel die Mappe als beschädigt meldet (leer, über 31 Zeichen,
  `[]:*?/\`, Apostroph am Rand, doppelt), lehnt `XLSXGenerator` mit `InvalidArgumentException` ab.

**HTML und XML**

- **Fehler behoben:** Text zwischen Kind-Elementen (`Login bei <b>Ihrer</b> Bank`) geht beim Rendern nicht mehr
  verloren, ebenso nach `withChild()` und `appendChildren()`. Neu: `Element::getNodes()` und `Element::withNodes()` für
  HTML und XML, `HTML\Document::getBodyNodes()` und `withBodyNodes()`. `XmlDocumentParser::toArray()` nennt den
  Gesamttext als `#value`. Kommentare und reine Einrückung werden weiter nicht übernommen.
- **Verhaltensänderung:** `HTMLDocumentBuilder::rawHtml()` gibt HTML wie dokumentiert unmaskiert aus (bisher maskiert)
  und bleibt im offenen Container. HTML aus fremder Quelle vorher mit `HTMLSanitizer` bereinigen. Neu: `Element::raw()`.
- **Verhaltensänderung:** `render()` maskiert den Inhalt von `script` und `style` nicht mehr; `</script` und `</style`
  darin werden zu `<\/script` und `<\/style`. Tag- und Attributnamen, die aus ihrer Stelle ausbrechen
  (`x onclick=…`), lösen beim Rendern eine `InvalidArgumentException` aus.
- **Verhaltensänderung:** `HTMLDocumentParser::extractText()` lässt `script`, `style` und `template` weg und trennt
  Blöcke durch einen Zeilenumbruch.

**iCalendar**

- **Fehler behoben:** `BYDAY` neben `BYMONTHDAY` wählt aus („Freitag der 13.“), `FREQ=YEARLY` mit `BYDAY` oder
  `BYMONTHDAY` ohne `BYMONTH` gilt für das ganze Jahr (`20MO`). `BYHOUR`, `BYMINUTE` und `BYSECOND` wirken mit einem Wert.
- **Verhaltensänderung:** `RecurrenceRule::fromString()` lehnt ab, was es bisher still überging: `BYWEEKNO`,
  `BYYEARDAY`, mehrere Uhrzeiten am Tag, unbekannte Teile und unlesbare Werte. `Document::expand()` zeigt dann nur
  DTSTART und die einzeln geänderten Termine und schreibt eine Warnung ins Protokoll.
- **Verhaltensänderung:** Unmögliche Daten (`20260230`) sind `null` statt des 2. März.

**CSV und E-Mail**

- **Fehler behoben:** `CSVDocumentParser::fromString()` behält leere Randfelder bei Tab-Trennung und entfernt den BOM.
- Neu: `CSV\Document::setGuardFormulaInjection()` und die Parameter `$guardFormulaInjection` und `$formulaPrefixes` an
  `CSVGenerator` entschärfen Formeln beim Export (CWE-1236). Vorgabe bleibt aus.
- **Fehler behoben:** Ein NUL-Byte im `Date`-Kopf ergibt in `EmlMessageParser` kein Datum statt eines `ValueError`.

**Dateien und Ordner**

- **Fehler behoben:** `File::mimeType()` und `File::chardet()` lieferten nach dem Austausch einer Datei am selben Pfad
  den Typ bzw. die Kodierung der alten. Beide richten sich jetzt nach dem Inhalt.
- **Fehler behoben:** Unter Linux und macOS fanden `File` und `Folder` vorhandene Dateien mit einem Windows-Gerätenamen
  (`aux.txt`, `con`) nicht; sie lassen sich jetzt lesen, kopieren und löschen. Neu anlegen lassen sie sich weiterhin nicht.
- **Verhaltensänderung:** `File::lineCount()` zählt nach dem letzten Zeilenumbruch keine leere Zeile mehr mit: `a\nb\n`
  sind zwei Zeilen, bisher drei.
- **Verhaltensänderung:** `Folder::copy()` und `ZipFile::createFromDirectory()` lassen symbolische Links aus und
  protokollieren das; `followSymlinks: true` folgt ihnen, bei `Folder::copy()` mit Schutz vor Kreisen. Ein Ziel innerhalb
  der Quelle lehnt `Folder::copy()` rekursiv mit `InvalidArgumentException` ab.
- `File::create()`, `createTemp()` und `write()` mit Rechten legen neue Dateien schon beim Öffnen nur für den Eigentümer
  an, statt die Rechte erst nach dem Schreiben zu setzen.
- Neu: `File::isOwnedByProcess()` prüft vor dem Benutzen einer Datei an einem vorhersagbaren Pfad, ob sie dem eigenen
  Benutzer gehört und kein Link ist.

**Archive**

- **Verhaltensänderung:** `ZipFile::create()` ersetzt ein vorhandenes Archiv, statt es zu ergänzen, und wirft, wenn keine
  der Quellen existiert. Schlägt das Packen fehl, bleibt das alte Archiv erhalten.
- **Verhaltensänderung:** Weicht ein Eintrag von der Größe in seinem Kopf ab, lehnen `ZipFile::extract()`,
  `readEntries()` und `readEntriesFromFile()` das Archiv ab, statt gekürzte Daten zu liefern.

**PDF, TIFF und Bilder**

- **Fehler behoben:** `PdfFile::encrypt()` und `decrypt()` gelten auch dann als gelungen, wenn qpdf die Datei nur mit
  Warnungen verarbeitet (Exitcode 3). Nach einem Fehler bleibt keine halbe Ausgabe liegen.
- **Fehler behoben:** Unter Ubuntu 26.04 scheiterten `PdfFile::encrypt()` sowie `decrypt()` mit Passwort, weil das
  AppArmor-Profil von qpdf die Argumentdatei ohne Endung sperrte.
- **Fehler behoben:** `TifFile::repair()` benannte eine Datei ohne Endung in den falschen Ordner um und ließ die Quelle
  nach einer gescheiterten Konvertierung unter dem neuen Namen zurück.
- **Verhaltensänderung:** Ohne `ext-exif` liefert `ImageRedactHelper` für JPEG mit EXIF-Daten null; bisher konnte der
  Balken bei gedrehten Aufnahmen neben der Stelle liegen.
- `OfficeHelper` benutzt die gemeinsame Profilvorlage nur, wenn sie dem eigenen Benutzer gehört und für andere
  geschlossen ist.

**Kryptografie und Security-Helfer**

- `CryptoHelper::decrypt()` lehnt bei CBC einen IV ab, der nicht 16 Byte lang ist. Das Format ist unverändert,
  gespeicherte Chiffrate bleiben lesbar.
- **Fehler behoben:** `encrypt()`, `secureHash()`, `createHmac()`, `rsaEncrypt()` und `rsaSign()` lehnten den Text `0`
  als leer ab.
- **Verhaltensänderung:** `SecurityHelper::checkRateLimit()` zählt gleichzeitige Anfragen unter einer Sperre. Ist der
  Zähler unlesbar oder gehört er einem anderen Benutzer, lehnt die Prüfung ab, statt von vorn zu zählen.
- **Verhaltensänderung:** Das CSRF-Geheimnis aus dem Temp-Ordner gilt nur, wenn die Datei dem eigenen Benutzer gehört und
  für andere geschlossen ist. Lässt es sich nicht ablegen, gilt es nur für den laufenden Prozess: dann `CSRF_SECRET` setzen.

**Paket**

- `composer.json` nennt jetzt alle Erweiterungen, die das Paket ohne Ersatz braucht: zusätzlich `ctype`, `iconv`,
  `mbstring` und `simplexml`. `openssl` steht für `CryptoHelper` unter `suggest`.

### 2.31.0 — Grenzen für XLSX, strenge Datumsprüfung, CSV ohne doppelte Kodierung

**XLSX**

- `XLSXDocumentParser` liest alle Teile der Mappe als Strom. Die Zahl der gelesenen Elemente (Zeilen, Zellen, Texte,
  Formate) und der aufgefüllten Leerzellen ist über alle Blätter zusammen begrenzt; die Elementgrenze folgt
  `$maxUncompressedBytes` (Vorgabe 256 MiB: 11 Millionen). Wird der Speicher unter `memory_limit` knapp, endet das
  Lesen mit `DocumentLimitExceededException::KIND_MEMORY` statt mit einem Abbruch des Prozesses.
- **Verhaltensänderung:** Fehlt der Teil zu einem Blatt oder zeigen zwei Blätter auf denselben, wirft der Parser eine
  `MalformedDocumentException`; bisher war das Blatt leer. Fehlerzellen liefern ihren Wert (`#DIV/0!`), bisher
  `#ERROR!`.
- **Fehler behoben:** `1E+20` ergab 0 oder `PHP_INT_MAX`, eine Ziffernfolge jenseits von `int` kippte auf
  `PHP_INT_MAX` und bleibt jetzt Text. Zahlenformate mit Einheiten (`0.0 "Std."`) machen aus der Zahl kein Datum mehr.

**CSV**

- Neu: `FieldInterface::getDecodedValue()` liefert den Inhalt der Zelle, `5" Rohr` für `"5"" Rohr"`. `getValue()`
  bleibt bei der Schreibweise der Datei (`5"" Rohr`).
- **Verhaltensänderung:** `Document::toAssoc()`, `getColumnByName()` und `getColumnByIndex()` liefern den Inhalt der
  Zelle, ohne Umschreibung durch die Typerkennung (`1.234,50` bleibt `1.234,50`). `HeaderLine::getColumnIndex()` findet
  eine Spalte unter beiden Schreibweisen.
- **Fehler behoben:** Lesen und Schreiben ergibt denselben Inhalt; bisher verdoppelte jeder Durchlauf die
  Anführungszeichen im Feld.
- **Fehler behoben:** Ein einzelnes Anführungszeichen im Text (`Rohr 1/2";5`) zog den Rest der Datei in ein Feld. Es
  betrifft jetzt nur seine Zeile, und der Fehler nennt sie. Mehrzeilige Datensätze tragen die Nummer ihrer ersten Zeile
  (bisher der letzten) und sind auf 16 MiB begrenzt (`CSVDocumentParser::MAX_RECORD_BYTES`).
- `CSVDocumentParser::countRows()` nimmt als letzten Parameter das Trennzeichen an.

**Datum und Zahlen**

- **Verhaltensänderung:** `DateHelper` liest streng. Überläufe (`2024-02-30`, `31.02.2024`, `24:00`) und relative
  Zusätze (`2024-01-01 +1 week`) sind kein Datum mehr, auch nicht in `isDateTime()` mit Format und in
  `parseWithCountryPreference()`. Ein Datum ohne Uhrzeit steht auf 00:00 statt auf der Uhrzeit des Aufrufs.
- `DateHelper::isValidDate()` und `getValidDateFormat()` ordnen ein zweistelliges Jahr dem Format mit `y` zu, `fixDate()`
  ergänzt es (`01.02.24` wird `01.02.2024`, bisher `01.02.0024`).
- **Fehler behoben:** `NumberHelper` liest `1.234.567` und `1,234,567` auch ohne Landesangabe als Tausender, bisher kam
  0 heraus. `toGermanFormatOrNull()` liefert null, wenn der Text keine Zahl ist.

**Prüfungen**

- `VatNumberHelper`, strenge Prüfung: niederländische Nummern bestehen nach Modulo 11 oder Modulo 97, spanische mit
  Kontrollbuchstaben nach der Buchstabenfolge der Agencia Tributaria, französische mit einem Buchstaben im Schlüssel
  nach dem Format. Spanische Nummern natürlicher Personen werden jetzt gerechnet (Modulo 23).
- `BankHelper` erkennt norwegische IBANs (15 Stellen).
- `PhoneNumberHelper::toE164()` und `normalize()` lassen die 0 nach der Ländervorwahl weg: `+49 (0) 30 …` wird `+4930…`,
  außer in Italien, wo sie zur Nummer gehört. `isPhoneNumber()` lehnt Text mit Ziffern (`Kd-Nr. 4711`) ab.
- `IPHelper::isInRange()` trifft mit ungültigem Präfix (`10.0.0.0/x`, `10.0.0.0/`) keine Adresse, bisher jede;
  `getCIDRRange()` wirft. `isGlobalIP()` schließt auch Multicast, 6to4, NAT64 auf interne Adressen und nicht
  vergebene IPv6-Bereiche aus.
- `WebLinkHelper::isReachable()` und `isOnline()` lösen A- und AAAA-Einträge auf, fragen Hosts mit einer nicht weltweit
  erreichbaren Adresse nicht an und verbinden zur geprüften Adresse statt den Namen noch einmal aufzulösen.

**iCalendar und Dateien**

- **Fehler behoben:** `UNTIL` ohne `Z` gilt in der Zone von DTSTART, als Datum bis zum Ende dieses Tages; ganztägige
  Serien endeten in Berlin einen Tag zu spät. Serien mit `COUNT` und `RecurrenceRule::occurrences()` ohne Fensterbeginn
  enden nicht mehr nach 10.000 Tagen.
- `ZipFile::extract()` begrenzt die angelegten Verzeichnisse auch dann, wenn nur `maxBytes` oder `maxRatio` gesetzt ist:
  zehn je Datei im Archiv, mindestens 1000.
- **Fehler behoben:** `Folder::delete('link/')` löschte den Inhalt des Linkziels. Mit und ohne Schrägstrich am Ende
  verschwindet nur der Link.

### 2.30.1 — Ordner gleichzeitig anlegen

- **Fehler behoben:** `Folder::create()` warf eine Ausnahme, wenn ein anderer Prozess denselben Ordner im selben Moment
  anlegte, obwohl der Ordner danach da war. Jetzt zählt nur, ob er am Ende existiert, auch bei Zwischenordnern.
- Scheitert das Anlegen wirklich, nennt die Ausnahme den Grund. Die PHP-Warnung daneben entfällt.

### 2.30.0 — Adressen lesen mit Zeitgrenze

- `File::read()` und `File::tryRead()` nehmen für Adressen (`http`, `https`) HTTP-Optionen an, z. B.
  `File::tryRead($url, ['timeout' => 2])`. Ohne Angabe gelten jetzt wie bei `openStream()` und `download()` 30 Sekunden
  und höchstens 5 Weiterleitungen; bisher wartete der Aufruf `default_socket_timeout` ab (meist 60 Sekunden).
- `File::tryRead()` schreibt auch bei einer Adresse kein Protokoll. Das ist der Weg für Abfragen, deren Adresse
  persönliche Angaben enthält.

### 2.29.1 — try-Methoden still auch bei unmöglichen Pfaden

- `File::tryRead()` und die übrigen try-Methoden warfen bei leerem Pfad oder NUL-Byte noch einen `ValueError`. Jetzt
  gilt das wie eine fehlende Datei.

### 2.29.0 — Links beim Löschen, Dateien mit mehreren Bewerbern

- **Fehler behoben:** `File::delete()` entfernte bei einem symbolischen Link dessen Ziel und ließ den Link stehen. Jetzt
  wird der Link entfernt, das Ziel bleibt, wie bei `Folder::delete()`.
- Neu für Dateien, die ein anderer Prozess jederzeit wegnehmen darf: `File::tryRead()`, `File::trySize()`,
  `File::tryModifiedTime()`, `File::tryDelete()` und `File::tryRename()`. Sie melden einen Fehlschlag mit null oder
  false, werfen nicht und schreiben kein Protokoll. `tryDelete()` und `tryRename()` sagen damit auch, welcher Prozess
  den Zuschlag bekam. `Folder::tryDelete()` entfernt ein Verzeichnis nur, wenn es leer ist.
- Neu: `JsonHelper::tryDecode()` und `JsonHelper::tryEncode()` (null statt Ausnahme, ohne Protokoll). Die Ausnahmen von
  `decode()` und `encode()` tragen jetzt die `JsonException` als Vorgänger.
- Neu: `IPHelper::isGlobalIP()`, das anders als `isPublicIP()` auch Provider-Netze (100.64.0.0/10) ausschließt.
- `File::append()` sperrt die Datei mit `lock: true` beim Schreiben. `Folder::isReadable()` und `Folder::isWritable()`
  prüfen mit `logging: false` still, wie es `File` schon konnte.

### 2.28.0 — PHPStan-Regel: Helfer statt roher PHP-Funktionen

- Neu: `CommonToolkit\PHPStan\PreferToolkitHelperRule` mit eigener Einbindungsdatei `phpstan-helper-rules.neon`.
  Sie nennt zu rohen Aufrufen wie `is_file()` oder `number_format()` den passenden Helfer. Ohne die Einbindung
  ändert sich nichts.

### 2.27.0 — Zeitstempel in CSV-Feldern, Whisper ohne Text im Protokoll

- Ein ungequotetes CSV-Feld mit Zone, Sekundenbruchteilen oder ohne Sekunden (`2026-07-01T08:00:00Z`,
  `2026-07-01 08:00:00 +0200`, `2026-07-01T08:00`) behält beim Schreiben seinen Text; vorher kam eine zerstörte
  Zeichenfolge heraus. Ein Datum mit Excel-Textpräfix (`'2026-07-01`) behält seine Schreibweise, vorher stand dort die
  Uhrzeit des Laufs. `DateHelper::detectDateTimeFormat()` liefert für solche Zeitstempel weiter `'strtotime'`, jetzt als
  `DateHelper::FORMAT_STRTOTIME`: kein Format für `date()`.
- **Verhaltensänderung:** `DateHelper::parseDateTime()` liefert sie in der Zone des Werts statt in UTC, derselbe
  Zeitpunkt. `2026-07-01T00:30` lag in Berlin bisher auf dem 30.06.
- `DateHelper::parseFlexible()` liest zweistellige Jahre wie `parseDateTime()`: `03.02.26`, `03/02/26`, `03-02-26` und
  `030226` sind der 3. Februar 2026, bisher kam das Jahr 0026 (oder 0003) heraus. Ein- und dreistellige Jahre sind kein
  Datum mehr. Vierstellige Jahre und ISO-Angaben liest es wie bisher.
- `CSV\StringHelper::detectDelimiterByConsistency()` hält ein Dezimalkomma je Zeile nicht mehr für das Trennzeichen,
  wenn ein anderes Zeichen die meisten Zeilen gleich zerlegt.
- `MediaHelper::transcribeWhisper()` schreibt den gesprochenen Text in kein Protokoll: Whisper läuft mit
  `--verbose False`, Fehlerzeilen nennen nur das Ende des Fehlerkanals. Neu: `ShellResult::errorTail()`.

### 2.26.0 — Lesen in linearer Zeit, eine Ladestelle für fremdes XML

- Neu: `XmlHelper::loadUntrusted()` lädt fremdes XML in ein vorhandenes `DOMDocument`, weist Entity-Deklarationen und
  ohne `$allowDoctype` jede DOCTYPE ab und meldet Fehler mit Zeile; dazu `declaresEntities()`, `hasDoctype()` und
  `validateSchema()`. Alle XML-Leser des Toolkits gehen darüber. Eine DOCTYPE ohne Entities (RSS 0.91, Property-Listen,
  BMEcat) bleibt dort lesbar, und der libxml-Fehlermodus des Aufrufers bleibt stehen.
- `XLSXDocumentParser` liest Blätter mit `XMLReader` (**neu benötigt: `ext-xmlreader`**). DOCTYPE, Spalten hinter XFD
  und mehr als fünf Millionen aufgefüllte leere Zellen je Blatt lehnen ab; ein beschädigtes Blatt ist ein Fehler statt
  eines leeren Blatts.
- `StringHelper::splitTextToArray()`, der CSV-Zerleger und `HTMLSanitizer` rechnen linear. Unter PHP 8.4+ liest der
  Sanitizer extrem verschachteltes HTML mit libxml2; ein Tag endet nach 200 Attributen.
- `HTMLSanitizer` und `HTMLDocumentParser` verlieren keinen Inhalt mehr hinter tiefer Verschachtelung, bei der libxml2 je
  nach Fassung ab 256 oder 2048 Ebenen still aufhört zu lesen. Gibt es trotzdem auf, kommt eine
  `DocumentLimitExceededException` (`depth`) statt eines Teilergebnisses. Beide lesen auch, was hinter `</body>` oder
  `</html>` steht, etwa einen angehängten Hinweis.
- **Verhaltensänderung CSV:** Eine nach RFC 4180 gültige Zeile wird auch so gelesen (`""";a"` ist `";a`), erst danach
  greift die Toleranz für mehrfach umwickelte Felder. Meldungen nennen Zeile, Lage und Länge statt des Inhalts. Neu:
  `CSVDocumentParser::fromStringWithLiteralQuotes()` und `$literalQuotes` an `parseLineToFields()`/`parseLineToValues()`
  nehmen ein Anführungszeichen mitten im Feld als Zeichen; `isBlankRow()` erkennt eine Zeile ohne Inhalt.
- **Verhaltensänderung Beträge:** „5,-“ und „5,--“ sind 5,00, U+2212 und U+2013 am Rand ein Minus. Neu:
  `NumberHelper::normalizeAmountStringOrNull()` liest dazu Währungscode und CR/DR und liefert `null`, wenn etwas übrig
  bleibt.
- `ZipFile::extract()`: `./` und `dir\` sind Verzeichnisse, unter Windows reservierte Namen bekommen ein `_`,
  `skipEntry` bekommt den entstehenden Pfad, `maxEntries` begrenzt auch die angelegten Verzeichnisse (Zehnfaches), und
  Schreibfehler nennen nur die Nummer des Eintrags.
- `HTMLSanitizer::allowsHref()` verbietet Webadressen mit Benutzerangabe (`https://bank.example@boese.example`) und
  unsichtbare Zeichen jenseits von ASCII.
- `AuthenticationResultsParser::selectTrusted()` vergleicht die authserv-id der Kopfzeile bytegenau; Unicode-Varianten
  der eigenen ID gelten als fremd.
- `ImageRedactHelper` dreht die EXIF-Ausrichtungen 5 und 7 richtig; die Schwärzung traf dort die falsche Stelle.
  `$maxPixels` (Voreinstellung 120 Megapixel) greift vor dem Dekodieren.
- iCalendar: Serien ohne COUNT erscheinen auch mehr als 10.000 Tage nach DTSTART, ein doppelt genannter Tag ergibt einen
  Termin. `ICalendarParser` nimmt `$maxBytes`, `RecurrenceRule::occurrences()` `$windowStart`.
- `CurrencyCode` kennt SLE, STN, VES, XCG und ZWG. `StringHelper::stripInvalidXmlChars()` entfernt auch U+FFFE, U+FFFF
  und einzelne Surrogate.
- PHP 8.2 bis 8.6 (bisher 8.1 bis 8.5; 8.1 prüfte die CI schon länger nicht mehr).

### 2.25.1 — Archivname nicht in der Fehlerzeile

- Scheitert ein Archiv an seinem Inhalt (beschädigt, Zip-Slip, unlesbarer Eintrag), nennt die Fehlerzeile von
  `ZipFile` im Log das Archiv nicht mehr; die Exception nennt es weiter (`<Meldung>: <Archiv>`). Der Name eines
  Archivs stammt oft vom Absender (hochgeladene Datei, Mailanhang). Betroffen: `extract()`, `readEntriesFromFile()`,
  `listContents()` und `isValid()`, das ohne Exception nur noch den Grund loggt. Meldungen über Dateioperationen
  („nicht gefunden“, Fehler beim Erstellen) behalten ihren Pfad.
- Exception-Texte: `Fehler beim Lesen von Eintrag N: <Archiv>` statt `… aus <Archiv>`,
  `Fehler beim Öffnen der ZIP-Datei (Code: N): <Pfad>` statt `…: <Pfad> (Code: N)`. Signaturen bleiben unverändert.

### 2.25.0 — Angaben aus Rechnungstext, Firmennamen, Zeilendiff, Bilder schwärzen

- `SearchMode::WORD_START` (Wortanfang) und `SearchMode::WORD` (ganzes Wort) für `StringHelper::containsKeyword()`:
  Wortgrenzen nach Unicode-Buchstaben und -Ziffern, Leerraum im Begriff trifft jeden Leerraum (auch Zeilenumbrüche).
  Neu: `StringHelper::matchingKeywords()` liefert die getroffenen Begriffe (getrimmt, ohne Dubletten, in
  Eingabereihenfolge, optional mit Mindestlänge).
- Neu: `VatNumberHelper::extractVatIds()` und `::extractVatId()` finden USt-IdNr. in freiem Text, überlappend
  gesucht und tolerant gegen Leerzeichen, Punkte und Bindestrich nach dem Länderpräfix („DE 123 456 788“,
  „CHE-123.456.789 MWST“); normalisiert, ohne Dubletten, mit `$strict` nur mit gültiger Prüfziffer, mit
  `$unknownCountries` auch in der Form unbekannter Länder. Fortsetzungen mit `-` oder `/` (Beleg- und
  Aktenzeichen) zählen nicht.
- Neu: `TaxNumberHelper::extractStNrs()` findet beschriftete Steuernummern („Steuer-Nr.“, „St.-Nr.“, „Steuernummer“,
  „Steuer-Nummer“), ohne `$requireLabel` auch unbeschriftete mit Schrägstrichen; Ergebnis ist die Liste der
  Schreibweisen im Text, je Ziffernfolge einmal (Vergleichswert über `normalize()`).
- Neu: `Helper\Data\CompanyNameHelper` (`normalize()`, `legalForm()`, `stripLegalForm()`, `coreTokens()`,
  `sameCompany()`, `tokensMatch()`, `mentionedIn()`): Rechtsformen werden als Wortfolge erkannt (GmbH & Co. KG,
  UG (haftungsbeschränkt), e. K., e. V., PartG mbB, KGaA, Ges.m.b.H., S.à r.l., Ltd., Inc. u. a.); Kurzformen wie
  AG, KG oder SE nur am Namensende. Eigene Füllwörter übergibt der Aufrufer.
- Neu: `Helper\Data\AddressHelper::extractBlocks()` findet Anschriftenblöcke (Name, Straße, PLZ, Ort, Land) in
  Textzeilen, als Absenderzeile oder untereinander; PLZ geprüft mit `PostalCodeHelper`, Land aus Präfix („D-“,
  „CH-“), Folgezeile oder Segment nach dem Ort.
- Neu: `Helper\Data\DiffHelper` mit `lines()` (Zeilendiff zweier Texte) und `sequence()` (Opcodes mit Indizes für
  beliebige Folgen); LCS mit Obergrenze für die Rechenzellen, darüber grob (alles weg, alles neu).
- Neu: `Helper\Media\ImageRedactHelper::redact()` schwärzt relative Rechtecke in JPEG, PNG und WebP, wendet bei JPEG
  vorher die EXIF-Drehung an und kodiert neu (Metadaten entfallen); `null`, wenn das Bild nicht lesbar ist oder GD
  fehlt. `ext-gd` und `ext-exif` stehen unter `suggest`.
- **Verhaltensänderung CSV:** Ein escaptes Paar vor dem Trennzeichen schließt das Feld nicht mehr
  (`"Artikel ""A""; rot"` ist ein Feld), ganz umwickelte Exportzeilen (`"Datum,""Empfänger"",""Betrag"""`) sind
  nach RFC 4180 ein Feld mit dem inneren CSV als Inhalt. Mehrfach gewrappte Felder (`""60,00""`) schließen wie bisher.
- Signaturen bestehender Methoden bleiben unverändert.

### 2.24.0 — DOCTYPE nach dem Parsen, Tenants gemeinsamer Plattformen, Freemail

- `XmlHelper::safeLoadDom()`/`safeLoadInto()` prüfen die DOCTYPE zusätzlich am geparsten Dokument. Die Suche nach
  `<!DOCTYPE` im Rohtext sah nur ASCII-kompatible Kodierungen; ein Dokument in UTF-16 kam mit DOCTYPE und Entities
  durch. `FeedParser` weist Entity-Deklarationen ebenso nach dem Parsen ab; eine DOCTYPE ohne Entities (RSS 0.91)
  bleibt lesbar.
- Neu: `DomainHelper::SHARED_TENANT_SUFFIXES` — Plattformen, unter denen jeder Kunde einen Tenant als Subdomain
  führt und die die Public Suffix List nicht nennt (`onmicrosoft.com`, `mail.onmicrosoft.com`, `onmicrosoft.de`,
  `sharepoint.com`, `zendesk.com`, `freshdesk.com`, `atlassian.net`). Sie gelten als private Suffixe.
  **Verhaltensänderung:** `registrableDomain('firma.onmicrosoft.com')` ist `firma.onmicrosoft.com` statt
  `onmicrosoft.com`, `publicSuffix()` entsprechend; `DomainSimilarityIndex` trennt die Tenants und findet
  Doppelgänger zwischen ihnen.
- `EmailHelper::isFreeEmailProvider()` kennt `online.de`, `zoho.com` und `zohomail.com`.
- Signaturen bleiben unverändert.

### 2.23.0 — RSS/Atom, HR-Nummer aus Text, Mischtext in HTML-Elementen, Subadressen

- Neu: `Parsers\FeedParser` mit `fromString()` und `tryFromString()` für RSS 0.9x/2.0, RSS 1.0 (RDF) und
  Atom 1.0, dazu `Entities\Feed\Feed` und `FeedItem` (siehe „RSS- und Atom-Feeds“).
- Neu: `CompanyIdHelper::extractHRNumber()` findet die Registernummer in freier Registerangabe („HRB 12345,
  Amtsgericht Musterstadt“, „AG Musterstadt, HR B 1234“) und liefert Präfix, Nummer, Suffix und Ort des
  Registergerichts; `parseHRNumber()` bleibt streng.
- Neu: `Entities\HTML\Element::getText()` liefert den Text samt Nachfahren in Dokumentreihenfolge; aus dem
  `HTMLDocumentParser` auch den Text zwischen Kind-Elementen, der in `getContent()` fehlt (`null`, sobald
  Kinder da sind). Der Konstruktor hat dafür den optionalen fünften Parameter `$text`.
- `EmailHelper::normalize()` mit dem optionalen Parameter `$removeSubaddress` (`name+zusatz@` →
  `name@`); ohne ihn bleibt das Verhalten gleich.
- `EmailHelper::isFreeEmailProvider()` kennt mehr Domains: Länderdomains von Yahoo, Outlook, Hotmail und Live,
  `gmx.com`, `magenta.de`, `aol.de`, Posteo-, Proton- und Tuta-Domains u. a.

### 2.22.0 — Authentication-Results und ähnliche Domains

- Neu: `Parsers\AuthenticationResultsParser` mit `parse()`, `tryParse()` und `selectTrusted()` für
  `Authentication-Results` (RFC 8601) und `ARC-Authentication-Results` (RFC 8617), dazu
  `Entities\Mail\AuthenticationResults` und `AuthenticationResult` (siehe „Authentication-Results“). Microsoft 365
  ohne authserv-id wird gelesen; `selectTrusted()` nimmt sie nur auf Wunsch und nur als oberste Kopfzeile.
- Neu: `Helper\Data\DomainHelper` (`normalize()`, `toUnicode()`, `publicSuffix()`, `registrableDomain()`,
  `skeleton()`, `isMixedScript()`) und `Helper\Data\DomainSimilarityIndex` mit dem Ergebnis
  `ValueObjects\DomainSimilarity` und den Gründen `Enums\DomainSimilarityReason` (siehe „Ähnliche Domains“).
- Neue Datendateien: `data/public_suffix_list.dat` (MPL 2.0) und `data/unicode/confusables.txt` mit
  `data/unicode/LICENSE.txt` (Unicode License V3).

### 2.21.0 — HTML-Sanitizer, Linkziele im Text, mbox und VTODO

- Neu: `Helper\Data\HTML\HTMLSanitizer` mit `HTMLSanitizerPolicy` (unveränderlich, Voreinstellung
  `richText()`: p, br, strong, em, u, ul, ol, li, a[href] mit https/mailto). Die Ausgabe wird aus der Positivliste
  neu aufgebaut; Grenzen werfen `DocumentLimitExceededException`. Ab PHP 8.4 liest der HTML5-Parser, davor
  libxml2; die Sicherheit hängt nicht am Parser.
- `StringHelper::htmlToText()` mit den optionalen Parametern `$linkTargets` und `$blankLineBetweenParagraphs`;
  ohne sie bleibt das Verhalten gleich.
- Neu: `Parsers\MboxReader` und `Entities\Mail\MboxEntry` (siehe „mbox-Dateien“).
- `ICalendarParser` liest VTODO (`Document::getTodos()`, `Entities\ICalendar\Todo`); `Event` und `Todo` teilen
  die Basis `Component`, `Event` behält seine API.
- `ZipFile` nennt Einträge in Log- und Exception-Meldungen nur noch mit ihrer Nummer, nie mit dem Namen aus dem
  Archiv; Namen können Betreffzeilen oder Personendaten tragen.

### 2.20.0 — iTIP-Methode und SEQUENCE

- `Document::getMethod()`, `getCalendarProperty()`, `getCalendarProperties()` und `Event::getSequence()`.

### 2.19.0 — Internet-Nachrichten (.eml) lesen

- Neu: `Parsers\EmlMessageParser` (RFC 5322 mit MIME) liefert dieselbe `Entities\Mail\Message` wie der
  `OutlookMessageParser`: `fromFile()`, `fromString()` und die billige Prüfung `assertStructure()`. Reines PHP,
  linear in der Eingabe, mit Grenzen für Dateigröße, Anhänge, Tiefe eingebetteter Nachrichten und den Aufbau
  (Kopfbereiche, MIME-Teile, Verschachtelung).
- Neu: `DocumentLimitExceededException::KIND_STRUCTURE` (`structure`) für Grenzen des Nachrichtenaufbaus.

### 2.18.0 — Prüfziffern nach ISO/IEC 7064 MOD 97-10

- Neu: `Helper\Data\CheckDigitHelper` mit `mod97Remainder()`, `mod97CheckDigits()` (zweistellig, 02–98) und
  `isValidMod97()`. Buchstaben zählen A = 10 … Z = 35, Kleinbuchstaben wie Großbuchstaben; leere Eingabe oder
  andere Zeichen werfen bei Rest und Prüfziffer eine `InvalidArgumentException`, `isValidMod97()` liefert `false`.
  Reines PHP, unabhängig von bcmath und Locale.
- `CreditorReferenceHelper`, `CompanyIdHelper::validateLEI()`, `CreditorIdHelper::validateCreditorId()`/
  `calculateCheckDigits()` und `BankHelper::checkIBAN()`/`generateIBAN()` rechnen damit; ihre eigenen Kopien
  sind entfernt. Für gültige Eingaben bleiben alle Ergebnisse gleich (Gegenprobe mit 44 000 Zufallswerten).
- **Verhaltensänderung bei ungültigen Zeichen:** `CreditorIdHelper::calculateCheckDigits()` (und damit
  `generate()`) liefert für eine nationale Kennung mit anderen Zeichen als A–Z und 0–9 `null` wie bei den übrigen
  Fehlern. Bis 2.17 warf bcmath einen `ValueError` oder las `+`, `-` und `.` als Vorzeichen bzw. Dezimalpunkt
  (`-5` ergab „101“). `BankHelper::generateIBAN()` wirft für eine solche Kontonummer eine
  `InvalidArgumentException`; bis 2.17 fielen die Zeichen still aus der Rechnung und die IBAN war ungültig.
- `checkIBAN()` und `generateIBAN()` brauchen bcmath nicht mehr (die `RuntimeException` ohne bcmath entfällt).
- **Verhaltensänderung:** `BankHelper::checkIBAN()` verlangt an Stelle 3–4 Ziffern (ISO 13616). Bis 2.17 bestanden
  Buchstabenpaare als Prüfziffer, wenn sie die Mod-97-Rechnung zufällig erfüllten (`DECZ370400440532013000`).

### 2.17.1 — Härtung aus der App-Integration

- `CompoundFileReader` (und damit `OutlookMessageParser`): FAT und MiniFAT werden auf die Einträge gekürzt, die
  die Datei überhaupt haben kann (Sektorzahl bzw. Größe des Mini-Streams). Eine Datei aus fast nur FAT-Sektoren
  kostete bisher ein Vielfaches ihrer Größe an Speicher (10 MB Datei: +70 MB Spitze, jetzt +4 MB). Ergebnisse
  gültiger Dateien bleiben gleich.
- `StringHelper::htmlToText()` läuft linear: `<style>`/`<script>`-Blöcke und Kommentare ohne Ende sowie Tags ohne
  `>` lösten bisher quadratische Laufzeit aus (1 MB nicht geschlossener `<style>`-Tags: 84 s, jetzt unter 0,2 s).
  Das Ergebnis ist unverändert, auch für nicht geschlossene Blöcke (sie bleiben wie bisher als Text stehen).
- `BankHelper::extractIBANs()`/`extractIBAN()`: Nach einem Treffer geht die Suche hinter der IBAN weiter, nicht
  hinter dem ganzen Suchtreffer — großgeschriebene Wörter zwischen zwei gruppierten IBANs („… 00 UND DE02 …“)
  verschluckten bisher die zweite. **Verhaltensänderungen:** IBANs werden auch kleingeschrieben gefunden
  („de89 3704 …“, Ergebnis groß), in beiden Modi; im leerzeichentoleranten Modus sucht ein Fehltreffer ab dem
  nächsten Zeichen weiter („Ref AB12 DE02 1203 …“ findet DE02…). Ein angeklebtes Wort in der anderen Schreibweise
  gehört wie bisher nicht zur IBAN („…3000und“). Bei durchgehend großgeschriebenem Text ohne Leerzeichen ist das
  Ergebnis unverändert; mit `$spaceTolerant` werden höchstens zusätzliche IBANs gefunden.
- `VatNumberHelper::validateVatId()` (strikt) und `VatNumber::of()`/`tryFrom()`: rumänische USt-IdNr. werden mit
  der CUI-Prüfziffer geprüft (bisher ohne). Die Formatregel bleibt „RO“ + 2 bis 10 Ziffern; neu ist nur, dass die
  erste Ziffer keine 0 sein darf. „RO12“ hat also ein gültiges Format, scheitert aber strikt an der Prüfziffer.
  Die Längenregeln der übrigen Länder sind gegen die GOV.UK-Tabelle der EU-Formate geprüft und unverändert.
- `File::sanitizeDisplayName()`: unsichtbare Unicode-Formatzeichen (Kategorie Cf: Richtungssteuerung wie U+202E,
  Nullbreiten-Zeichen, BOM, weiches Trennzeichen) werden entfernt — „Rechnung\u{202E}fdp.exe“ erschien als
  „Rechnungexe.pdf“. C1-Steuerzeichen und die Zeilen-/Absatztrenner U+2028/U+2029 werden wie C0-Steuerzeichen zu `_`.
- Signaturen bleiben unverändert.

### 2.17.0 — Girocode lesen, Outlook-Nachrichten lesen

- Neu: `Parsers\Payment\EpcQrParser::parse()` / `::tryParse()` mit Ergebnis `Entities\Payment\EpcQrPayment` und
  `Enums\Payment\EpcQrCharset` — Gegenstück zum `EpcQrBuilder`. Ungültige Nutzlast wirft
  `Exceptions\Parsers\InvalidEpcQrPayloadException` (mit `getField()`), eine IBAN mit falscher Prüfziffer steht
  im Ergebnis (`isIbanValid()`).
- `EpcQrBuilder`: Grenzen als öffentliche Konstanten (`MAX_LINES`, `MAX_NAME_LENGTH`, `MAX_REFERENCE_LENGTH`,
  `MAX_REMITTANCE_LENGTH`, `MAX_NOTE_LENGTH`, `MIN_AMOUNT`, `MAX_AMOUNT`, `PURPOSE_PATTERN`, …), die der Parser
  mitbenutzt. **Verhaltensänderung:** Name, Referenz, Verwendungszweck und Hinweis mit Zeilenumbruch werfen jetzt
  eine `InvalidArgumentException` — bisher entstand eine Nutzlast, in der alle folgenden Felder verrutscht waren
  (ein Umbruch im Namen schob eine fremde Zeile an die IBAN-Stelle).
- Neu: `Parsers\OutlookMessageParser` (MS-OXMSG) mit den formatneutralen Entities `Mail\Message`, `Mail\Address`,
  `Mail\Recipient`, `Mail\Attachment` und `Enums\Mail\RecipientType`; `Parsers\CompoundFileReader` (MS-CFB,
  Version 3 und 4) mit `Entities\CompoundFile\DirectoryEntry`. Reines PHP, keine neue Abhängigkeit.
- Neu: `Exceptions\Parsers\MalformedDocumentException` (RuntimeException, `getDocument()`) für strukturell
  ungültige Eingaben; `DocumentLimitExceededException::KIND_DEPTH`.
- Neu: `StringHelper::encodingForCodepage()` — Windows-Codepage-Nummer (MAPI, RTF, DBF) zu einem Namen, den
  `convertToUtf8()` versteht.
- Signaturen bestehender Methoden bleiben unverändert.

### 2.13.0 — IBAN mit Folgetext, sicherer DOM-Lader, Wörter und Zeilen

- `BankHelper::extractIBAN()`/`extractIBANs()` mit `$spaceTolerant`: Folgt einer gruppierten IBAN auf
  derselben Zeile weiterer Text („IBAN DE89 3704 0044 0532 0130 00 BIC COBADEFFXXX“), gilt der Teil bis zur
  Länderlänge als IBAN, wenn er an einer Gruppengrenze endet. Bis 2.12 lieferte das `null`, weil das Muster
  bis zu 30 Zeichen in den Folgetext griff. Endet die Länderlänge mitten in einer Gruppe, bleibt es keine IBAN.
- Neu: `XmlHelper::safeLoadDom()` lädt XML als `DOMDocument`, weist DOCTYPE und Entity-Deklarationen ab, hält
  libxml-Fehler intern und lädt ohne Netzwerk. Neu: `XmlHelper::escape()` maskiert für XML (fünf vordefinierte
  Entities, ungültiges UTF-8 ersetzt).
- Neu: `CryptoHelper::hmac()` liefert HMAC als Hex oder Rohbytes, erlaubt leere Daten und protokolliert nichts
  (`createHmac()` bleibt Base64). `secureRandomInt()` schreibt den erzeugten Wert nicht mehr ins Debug-Log.
- Neu: `StringHelper::words()` (Leerraum einschließlich Unicode-Leerzeichen, ohne leere Teile) und
  `StringHelper::lines()` (`\r\n`, `\r`, `\n` gleich, optional ohne Leerzeilen).

### 2.12.2 — Franken und US-Dollar als Schreibweise

- `CurrencyCode::getUniqueSymbols()` kennt `Fr.`/`SFr.` für den Schweizer Franken und `US$` für den
  US-Dollar. `fromSymbol('Fr.')` liefert CHF, `getSymbols()` nennt die Schreibweisen vor dem geteilten
  Zeichen, und der `AmountTokenizer` liest „Total Fr. 1'234.50“ als CHF-Betrag; „Fr.“ ohne Betrag daneben
  (Anrede) bleibt keine Währung.

### 2.10.1 — Whisper nur mit geprüfter WAV

- `MediaHelper::transcribeWhisper()` gibt Whisper nicht mehr die Rohdatei: Erst wandelt das eigene FFmpeg mit
  Protokollgrenze (`-protocol_whitelist file,pipe`) die Quelle in eine WAV (16 kHz mono), nur sie geht an Whisper.
  Whispers internes FFmpeg kennt diese Grenze nicht; eine präparierte Playlist oder ein Container mit Verweisen
  scheitert jetzt an der Wandlung, statt nach außen zu greifen. Die Zeitgrenze gilt für Wandlung und Whisper
  zusammen.

### 2.10 — Nichts läuft mehr unbegrenzt

- `Shell::run()` und `Shell::execute()`: `$timeout = null` heißt jetzt Standard-Zeitgrenze
  (`Shell::getDefaultTimeout()`, 180 s), nicht mehr „unbegrenzt“. `0`, negative Werte, `INF` und `NAN` werfen
  wie bei `executeShellCommand()` eine `InvalidArgumentException` (bis 2.9 hießen `0`/`INF` „ohne Grenze“).
  Startet ein Programm nicht, wirft `run()` eine `RuntimeException` ohne Argumente in der Meldung (statt der
  Symfony-Exception mit der ganzen Befehlszeile).
- Neu: `Shell::scaledTimeout()` und `Shell::MAX_SCALED_TIMEOUT` (4 h) für Fristen, die mit der Eingabe wachsen.
- `MediaHelper`, `OfficeHelper` und die chardet-Erkennung in `File` leiten ohne eigene Angabe eine skalierte
  Frist ab (Medienlänge, Textlänge, Dateigröße), FFmpeg-Proben nehmen `Shell::TIMEOUT_PROBE`. Neu dafür:
  `MediaHelper::mediaTimeout()` mit `TRANSCODE_SECONDS_PER_MEDIA_SECOND`, `TRANSCRIBE_SECONDS_PER_MEDIA_SECOND`,
  `TRANSCRIBE_TIMEOUT_BASE`, `SPEECH_SECONDS_PER_CHARACTER`; `OfficeHelper::convertTimeout()` mit `TIMEOUT_BASE`
  und `TIMEOUT_PER_MEGABYTE`.
- `executeShellCommand()`: Warnung und Exception nennen nur Programmname und Exit-Code, die Exception zusätzlich
  die letzten fünf Ausgabezeilen — nie mehr die Befehlszeile (vorher „Fehler bei der Ausführung des Kommandos:
  <Befehlszeile>“ und die ganze Ausgabe). Startfehler setzen `$resultCode` auf `-1` und folgen `$throwException`.
- Migration: Wer `null`, `0` oder `INF` an `run()`/`execute()` gab, um bewusst ohne Grenze zu laufen, gibt
  eine große, endliche Zahl an. Wer Meldungen nach der Befehlszeile durchsucht hat, liest den Programmnamen.
- Signaturen bleiben unverändert.

### 2.9 — Zeitgrenze für jeden Prozessaufruf

- `Shell::executeShellCommand()`/`executeShell()` laufen über Symfony Process statt `exec()` und haben eine
  Zeitgrenze: neuer letzter Parameter `?float $timeout` (Standard `Shell::DEFAULT_TIMEOUT` = 180 s, prozessweit
  über `Shell::setDefaultTimeout()`), `Shell::TIMEOUT_PROBE` (30 s) für Proben. Ausgabe, Exit-Code, `2>&1`,
  `$expectedResultCode`, `$throwException`, PowerShell und Logging bleiben wie bei `exec()`; neu ist nur der
  Abbruch (`Shell::EXIT_TIMEOUT`). Die Standardeingabe ist leer statt geerbt.
- Beim Abbruch endet der ganze Prozessbaum (GNU `timeout`, eigene Prozessgruppe) — auch bei `Shell::run()`
  mit Zeitgrenze und auch, wenn der PHP-Prozess vorher stirbt. Siehe „Zeitgrenze für externe Programme“.
- Neu: `Shell::executeParallel()` (mehrere Befehle nebenläufig, Zeitgrenze je Befehl).
- Neu: PHPStan-Regel `CommonToolkit\PHPStan\NoDirectProcessCallRule` mit `phpstan-rules.neon`.
- `PdfFile`: Passwörter über eine qpdf-Argumentdatei statt auf der Befehlszeile; ein leeres Passwort bei
  `encrypt()` ist jetzt wirklich leer.
- `ShellChardet`: jeder Aufruf startet chardet mit Zeitgrenze; `start()`/`stop()` sind ohne Wirkung und
  `@deprecated` (der dauerhafte Prozess beendete sich nach der ersten Antwort und konnte bei unklarem Text
  hängen bleiben). `ShellExecutable::execute()` startet ohne Shell mit Standard-Zeitgrenze.
- `TifFile::merge()` wirft bei Fehlschlag oder Abbruch und löscht die halbe Ausgabe, statt Erfolg zu melden.
- `Java::execute()`/`executeClass()`: optionaler letzter Parameter `$timeout`.
- Signaturen bleiben kompatibel (neue Parameter nur am Ende, mit Vorgabewert).

### 2.6 — Externe Programme gehärtet (FFmpeg, LibreOffice, ImageMagick)

- `MediaHelper`: FFmpeg öffnet für die Eingabe nur noch lokale Dateien (`-protocol_whitelist file,pipe`).
  Eine Netzadresse als Eingabe von `convert()` wird abgelehnt.
- `OfficeHelper`: jeder Aufruf läuft mit einem gehärteten Profil (`config/libreoffice/registrymodifications.xcu`)
  und `--norestore --nolockcheck --nodefault`. **Verknüpfte** Inhalte eines Dokuments (Bilder, Abschnitte,
  Tabellen) werden nicht mehr geladen, Makros nicht ausgeführt; eingebettete Inhalte bleiben. Die Profilvorlage
  liegt jetzt unter `<tmp>/commontoolkit-lo-template-<uid>-<fingerabdruck>` — das alte Verzeichnis ohne
  Fingerabdruck wird nicht mehr benutzt und kann gelöscht werden.
- `ImageCropHelper`: optionaler letzter Parameter `$coder` in den `crop*`-Methoden und `getImageDimensions()`;
  ohne ihn unverändert. `TifFile::repair()` liest die Eingabe mit dem Coder ihres geprüften MIME-Typs.
- Signaturen bleiben kompatibel. Einzelheiten und die empfohlene ImageMagick-Policy stehen unter
  „Externe Programme und nicht vertrauenswürdige Dateien“.

### 2.0 — `Money::of()` ist streng

- `Money::of()` wirft jetzt eine `InvalidArgumentException` bei Leerstring und
  nicht deutbarer Eingabe. Bis 1.x ergab das still `0.00` — ein falsch
  gelesenes Betragsfeld fiel so nie auf. Für „nicht angegeben“ gibt es
  `Money::ofNullable()` (liefert `null`, unverändert nachsichtig).
- Ein Währungscode in der Eingabe muss zur angeforderten Währung passen
  (`Money::of('12.34 USD', CurrencyCode::Euro)` wirft).
- Neu: `Money`, `Percentage` und `Quantity` lesen ihre eigene Textform
  (`"12.34 EUR"`, `"19.00 %"`, `"2.500 Stk"`) in `of()`/`ofNullable()`/`tryFrom()`.
  Eine fremde Einheit (`"2.5 kg"` für `Stk`) gilt als nicht deutbar.

Migration: Aufrufer, die leere oder fremde Strings an `Money::of()` geben,
auf `Money::ofNullable()` umstellen oder den Fall vorher behandeln.


Releases are tagged in Git; `git tag --sort=-v:refname` lists them (latest: v2.10.1). There is no separate changelog file — the tags and the commit history are the record.
