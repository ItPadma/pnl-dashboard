<?php

use App\Services\PajakMasukan\NomorFaktur;

it('reads a CoreTax number', function (string $input) {
    // When
    $faktur = NomorFaktur::parse($input);

    // Then
    expect($faktur->valid)->toBeTrue()
        ->and($faktur->nomor)->toBe('04012600470193936')
        ->and($faktur->kodeTransaksi)->toBe('04')
        ->and($faktur->status)->toBe('1')
        ->and($faktur->tahun)->toBe(2026);
})->with([
    'plain' => ['04012600470193936'],
    'leading apostrophe' => ["'04012600470193936"],
    'punctuation and spaces' => [' 0401.2600-470193936 '],
]);

it('reads an old e-Faktur number', function () {
    // When
    $faktur = NomorFaktur::parse('010.008-24.56911359');

    // Then
    expect($faktur->valid)->toBeTrue()
        ->and($faktur->nomor)->toBe('0100082456911359')
        ->and($faktur->kodeTransaksi)->toBe('01')
        ->and($faktur->status)->toBe('0')
        ->and($faktur->tahun)->toBe(2024);
});

it('keeps the original text of a number that is not a faktur', function (?string $input, string $nomor) {
    // When
    $faktur = NomorFaktur::parse($input);

    // Then
    expect($faktur->valid)->toBeFalse()
        ->and($faktur->nomor)->toBe($nomor)
        ->and($faktur->kodeTransaksi)->toBeNull()
        ->and($faktur->status)->toBeNull()
        ->and($faktur->tahun)->toBeNull();
})->with([
    'empty' => ['', ''],
    'null' => [null, ''],
    'claim' => ['POT KLAIM', 'POT KLAIM'],
    'supplier number' => ['9987426840', '9987426840'],
    'two numbers in one field' => ['04002600000931627,2399', '04002600000931627,2399'],
    'missing leading zero' => ['4002500048900418', '4002500048900418'],
    'unknown transaction code' => ['99878123456789012', '99878123456789012'],
    'CoreTax number with a digit missing' => ['0402600327262410', '0402600327262410'],
    'one digit too many' => ['040026004701939361', '040026004701939361'],
]);
