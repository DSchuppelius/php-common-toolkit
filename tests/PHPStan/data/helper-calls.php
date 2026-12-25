<?php

// Eingabe fuer PreferToolkitHelperRuleTest - wird analysiert, nie ausgefuehrt.

declare(strict_types=1);

namespace Tests\PHPStan\data;

class RoheAufrufe {
    public function gemeldet(string $datei, float $betrag): void {
        is_file($datei);
        \file_get_contents($datei);
        number_format($betrag, 2, ',', '.');
        json_decode('{}', true);
        filter_var($datei, FILTER_VALIDATE_IP);
        filter_var($datei, \FILTER_VALIDATE_EMAIL);
        pathinfo($datei, PATHINFO_EXTENSION);
    }

    public function erlaubt(string $datei): void {
        file_get_contents('php://input');
        filter_var($datei, FILTER_VALIDATE_BOOLEAN);
        filter_var($datei);
        pathinfo($datei, PATHINFO_FILENAME);
        basename($datei);
        json_encode([]);
        $name = 'is_file';
        $name($datei);
    }
}

class OhneVendor {
    public function lies(string $datei): bool {
        return is_file($datei);
    }
}
