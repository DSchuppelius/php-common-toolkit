<?php
/*
 * Created on   : Sat Dec 19 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DomainSimilarityReason.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace CommonToolkit\Enums;

/**
 * Warum eine Domain einer bekannten ähnelt
 * ({@see \CommonToolkit\Helper\Data\DomainSimilarityIndex}). Eine Ähnlichkeit
 * kann mehrere Gründe haben.
 */
enum DomainSimilarityReason: string {
    /** Hauptlabel nach Unicode TS #39 verwechselbar, mit Zeichen außerhalb ASCII (`pаypal` mit kyrillischem а). */
    case Confusable = 'confusable';

    /** Ein Label der Domain mischt Schriften (Latein mit Kyrillisch o. Ä.). */
    case MixedScript = 'mixed_script';

    /** Hauptlabel aus ASCII-Doppelgängern (`rn`/`m`, `vv`/`w`, `0`/`o`, `1`/`l`). */
    case AsciiLookalike = 'ascii_lookalike';

    /** Hauptlabel unterscheidet sich nur in Bindestrichen (`firma-gmbh` und `firmagmbh`). */
    case Hyphenation = 'hyphenation';

    /** Hauptlabel liegt nur wenige Bearbeitungen entfernt (vertauscht, fehlt, zusätzlich, ersetzt). */
    case EditDistance = 'edit_distance';

    /** Gleiches oder ähnliches Hauptlabel unter einem anderen öffentlichen Suffix (`.de` und `.com`). */
    case OtherSuffix = 'other_suffix';

    /** Die bekannte Domain steht als Subdomain einer fremden (`firma.de.example.net`). */
    case EmbeddedDomain = 'embedded_domain';
}
