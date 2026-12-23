<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * The Helsinki kaupunginosat (city districts).
 *
 * The numbers and names change very rarely, so they are kept in code
 * instead of being fetched. Source: the kartta.hel.fi name register
 * ("Kaupunginosa" rows) and the Kaupunginosajako layer, checked 2026-12-14.
 */
final class Districts {

  /**
   * District names by number: [Finnish, Swedish].
   *
   * @var array<int, array{string, string}>
   */
  public const array NAMES = [
    1 => ['Kruununhaka', 'Kronohagen'],
    2 => ['Kluuvi', 'Gloet'],
    3 => ['Kaartinkaupunki', 'Gardesstaden'],
    4 => ['Kamppi', 'Kampen'],
    5 => ['Punavuori', 'Rödbergen'],
    6 => ['Eira', 'Eira'],
    7 => ['Ullanlinna', 'Ulrikasborg'],
    8 => ['Katajanokka', 'Skatudden'],
    9 => ['Kaivopuisto', 'Brunnsparken'],
    10 => ['Sörnäinen', 'Sörnäs'],
    11 => ['Kallio', 'Berghäll'],
    12 => ['Alppiharju', 'Åshöjden'],
    13 => ['Etu-Töölö', 'Främre Tölö'],
    14 => ['Taka-Töölö', 'Bortre Tölö'],
    15 => ['Meilahti', 'Mejlans'],
    16 => ['Ruskeasuo', 'Brunakärr'],
    17 => ['Pasila', 'Böle'],
    18 => ['Laakso', 'Dal'],
    19 => ['Mustikkamaa-Korkeasaari', 'Blåbärslandet-Högholmen'],
    20 => ['Länsisatama', 'Västra hamnen'],
    21 => ['Hermanni', 'Hermanstad'],
    22 => ['Vallila', 'Vallgård'],
    23 => ['Toukola', 'Majstad'],
    24 => ['Kumpula', 'Gumtäkt'],
    25 => ['Käpylä', 'Kottby'],
    26 => ['Koskela', 'Forsby'],
    27 => ['Vanhakaupunki', 'Gammelstaden'],
    28 => ['Oulunkylä', 'Åggelby'],
    29 => ['Haaga', 'Haga'],
    30 => ['Munkkiniemi', 'Munksnäs'],
    31 => ['Lauttasaari', 'Drumsö'],
    32 => ['Konala', 'Kånala'],
    33 => ['Kaarela', 'Kårböle'],
    34 => ['Pakila', 'Baggböle'],
    35 => ['Tuomarinkylä', 'Domarby'],
    36 => ['Viikki', 'Vik'],
    37 => ['Pukinmäki', 'Bocksbacka'],
    38 => ['Malmi', 'Malm'],
    39 => ['Tapaninkylä', 'Staffansby'],
    40 => ['Suutarila', 'Skomakarböle'],
    41 => ['Suurmetsä', 'Storskog'],
    42 => ['Kulosaari', 'Brändö'],
    43 => ['Herttoniemi', 'Hertonäs'],
    44 => ['Tammisalo', 'Tammelund'],
    45 => ['Vartiokylä', 'Botby'],
    46 => ['Pitäjänmäki', 'Sockenbacka'],
    47 => ['Mellunkylä', 'Mellungsby'],
    48 => ['Vartiosaari', 'Vårdö'],
    49 => ['Laajasalo', 'Degerö'],
    50 => ['Villinki', 'Villinge'],
    51 => ['Santahamina', 'Sandhamn'],
    52 => ['Suomenlinna', 'Sveaborg'],
    53 => ['Ulkosaaret', 'Utöarna'],
    54 => ['Vuosaari', 'Nordsjö'],
    55 => ['Östersundom', 'Östersundom'],
    56 => ['Salmenkallio', 'Sundberg'],
    57 => ['Talosaari', 'Husö'],
    58 => ['Karhusaari', 'Björnsö'],
    59 => ['Ultuna', 'Ultuna'],
  ];

  /**
   * Finds a district by its Finnish or Swedish name.
   *
   * @param string $name
   *   The name; case, spaces and dashes are ignored.
   *
   * @return int|null
   *   The district number, or NULL.
   */
  public static function numberFromName(string $name): ?int {
    $name = NameRegister::normalizeName($name);

    foreach (self::NAMES as $number => $names) {
      if (in_array($name, array_map(NameRegister::normalizeName(...), $names), TRUE)) {
        return $number;
      }
    }
    return NULL;
  }

  /**
   * Converts a register value such as '047' or '2' to a district number.
   *
   * @param string $value
   *   The value.
   *
   * @return int|null
   *   The district number, or NULL for non-districts such as the sea ('099')
   *   or register villages (4xx).
   */
  public static function normalize(string $value): ?int {
    return ctype_digit($value) && isset(self::NAMES[(int) $value]) ? (int) $value : NULL;
  }

}
