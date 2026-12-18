<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/env.php';

/**
 * Smart Property Match & Listing Assistant.
 * - All matched properties come strictly from actual database records.
 * - Never invents listings, prices, addresses, utilities, or availability.
 * - Clearly labels whether results came from Rule-Based Database Matching or an external AI parser.
 */
final class Matching
{
    public static function matchProperties(array $properties, string $rawQuery): array
    {
        $q = trim($rawQuery);
        if ($q === '') {
            return [
                'engine' => 'rule-based',
                'engineLabel' => 'Rule-Based Database Matching',
                'criteria' => [],
                'matches' => [],
                'explanation' => 'Enter a description of what you need to match against live database listings.',
            ];
        }

        $engine = 'rule-based';
        $engineLabel = 'Rule-Based Database Matching';
        $criteria = self::extractCriteriaRuleBased($q);

        // Optional external AI extraction (only when configured in .env; never exposes keys to frontend)
        $aiProvider = strtolower((string)Env::get('AI_PROVIDER', 'none'));
        $aiKey = (string)Env::get('AI_API_KEY', '');
        if ($aiProvider !== 'none' && $aiKey !== '') {
            $parsed = self::tryExternalCriteriaExtraction($aiProvider, $aiKey, $q);
            if ($parsed !== null) {
                $criteria = array_merge($criteria, array_filter($parsed, fn($v) => $v !== null && $v !== [] && $v !== ''));
                $engine = 'ai-assisted';
                $engineLabel = 'AI-Assisted Database Matching (' . strtoupper($aiProvider) . ')';
            }
        }

        $results = [];
        foreach ($properties as $p) {
            $score = 0;
            $reasons = [];
            $missingInfo = [];

            $haystack = strtolower(implode(' ', [
                $p['title'] ?? '',
                $p['suburb'] ?? '',
                $p['city'] ?? '',
                $p['address'] ?? '',
                $p['type'] ?? '',
                $p['category'] ?? '',
                implode(' ', $p['amenities'] ?? []),
                $p['water'] ?? '',
                $p['power'] ?? '',
                $p['security'] ?? '',
                $p['description'] ?? '',
            ]));

            // Suburbs filter
            if (!empty($criteria['suburbs'])) {
                $sub = strtolower((string)($p['suburb'] ?? ''));
                $matchedSub = false;
                foreach ($criteria['suburbs'] as $targetSub) {
                    if (str_contains($sub, $targetSub)) {
                        $matchedSub = true;
                        $reasons[] = "Located in preferred area ({$p['suburb']})";
                        $score += 4;
                        break;
                    }
                }
                if (!$matchedSub) {
                    continue;
                }
            }

            // Max budget
            if (!empty($criteria['maxPrice'])) {
                if ((float)$p['price'] > (float)$criteria['maxPrice']) {
                    continue;
                }
                $reasons[] = "Within budget ({$p['currency']} {$p['price']}/mo <= {$criteria['maxPrice']})";
                $score += 3;
            }

            // Bedrooms
            if (!empty($criteria['minBeds'])) {
                if ((int)$p['beds'] < (int)$criteria['minBeds']) {
                    continue;
                }
                $reasons[] = "Has {$p['beds']} bedroom(s) (meets {$criteria['minBeds']}+ requirement)";
                $score += 2;
            }

            // Property type / category
            if (!empty($criteria['propertyType'])) {
                $want = strtolower($criteria['propertyType']);
                $actualType = strtolower((string)($p['type'] ?? ''));
                $actualCat = strtolower((string)($p['category'] ?? ''));
                if ($want === 'commercial') {
                    if ($actualCat !== 'commercial' && $actualType !== 'commercial') {
                        continue;
                    }
                    $reasons[] = 'Commercial property category';
                    $score += 4;
                } elseif (!str_contains($actualType, $want)) {
                    continue;
                } else {
                    $reasons[] = "Matches property type ({$p['type']})";
                    $score += 3;
                }
            }

            // Required amenities (honest check: do not silently treat missing info as confirmed)
            foreach ($criteria['amenities'] ?? [] as $reqAmen) {
                if ($reqAmen === 'water') {
                    if (str_contains($haystack, 'borehole')) {
                        $reasons[] = 'Borehole water listed';
                        $score += 2;
                    } elseif (!empty($p['water'])) {
                        $reasons[] = 'Water supply details provided (' . $p['water'] . ')';
                        $score += 1;
                    } else {
                        $missingInfo[] = 'Water supply details not provided';
                    }
                } elseif ($reqAmen === 'solar') {
                    if (str_contains($haystack, 'solar') || str_contains($haystack, 'generator') || str_contains($haystack, 'inverter')) {
                        $reasons[] = 'Backup power listed (' . ($p['power'] ?: 'Solar/Generator') . ')';
                        $score += 2;
                    } else {
                        continue 2;
                    }
                } elseif ($reqAmen === 'parking') {
                    if ((int)($p['parking'] ?? 0) > 0) {
                        $reasons[] = "Parking available ({$p['parking']} bay(s))";
                        $score += 2;
                    } else {
                        $missingInfo[] = 'Parking bay count not confirmed';
                    }
                } elseif ($reqAmen === 'fibre') {
                    if (str_contains($haystack, 'fibre') || str_contains($haystack, 'fiber')) {
                        $reasons[] = 'Fibre internet ready';
                        $score += 1.5;
                    }
                }
            }

            // Keyword relevance
            $words = array_filter(preg_split('/\s+/', strtolower($q)) ?: [], fn($w) => strlen($w) > 2);
            foreach ($words as $w) {
                if (str_contains($haystack, $w)) {
                    $score += 0.5;
                }
            }

            if ($score <= 0) {
                continue;
            }

            if (($p['verificationStatus'] ?? '') === 'Verified') {
                $score += 1;
                $reasons[] = 'Admin verified listing';
            }
            if (empty($p['virtualTourUrl'])) {
                $missingInfo[] = 'No virtual tour/video link supplied';
            }

            $results[] = [
                'propertyId' => (int)$p['id'],
                'score' => round($score, 2),
                'reasons' => $reasons,
                'missingInfo' => $missingInfo,
            ];
        }

        usort($results, fn($a, $b) => $b['score'] <=> $a['score']);

        $parts = [];
        if (!empty($criteria['suburbs'])) {
            $parts[] = implode(' / ', array_map('ucwords', $criteria['suburbs']));
        }
        if (!empty($criteria['propertyType'])) {
            $parts[] = $criteria['propertyType'];
        }
        if (!empty($criteria['minBeds'])) {
            $parts[] = $criteria['minBeds'] . '+ beds';
        }
        if (!empty($criteria['maxPrice'])) {
            $parts[] = '<= $' . number_format((float)$criteria['maxPrice']) . '/mo';
        }
        if (!empty($criteria['amenities'])) {
            $parts[] = implode(', ', $criteria['amenities']);
        }

        $count = count($results);
        $summary = $parts
            ? "Matched {$count} live listing(s) for " . implode(' · ', $parts)
            : "Matched {$count} live listing(s) for \"{$q}\"";

        return [
            'engine' => $engine,
            'engineLabel' => $engineLabel,
            'criteria' => $criteria,
            'ids' => array_map(fn($r) => $r['propertyId'], $results),
            'matches' => $results,
            'explanation' => "[{$engineLabel}] {$summary}",
        ];
    }

    private static function extractCriteriaRuleBased(string $rawQuery): array
    {
        $q = strtolower($rawQuery);
        $knownSuburbs = [
            'borrowdale', 'avondale', 'greendale', 'mount pleasant', 'highlands',
            'eastlea', 'harare cbd', 'cbd', 'belgravia', 'pomona', 'marlborough',
            'chisipite', 'milton park', 'newlands', 'alexandra park',
        ];
        $suburbs = [];
        foreach ($knownSuburbs as $s) {
            if (str_contains($q, $s)) {
                $mapped = $s === 'cbd' ? 'harare cbd' : $s;
                if (!in_array($mapped, $suburbs, true)) {
                    $suburbs[] = $mapped;
                }
            }
        }

        $maxPrice = null;
        if (preg_match('/(?:under|below|max|maximum|<|<=|less than|budget(?:\s+of)?|\$)\s*\$?\s*(\d{2,5})/i', $q, $m)) {
            $maxPrice = (int)$m[1];
        }

        $minBeds = null;
        $wordNums = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5];
        if (preg_match('/(\d)\s*(?:-|\s)*(?:bed|bedroom|br)/i', $q, $m)) {
            $minBeds = (int)$m[1];
        } elseif (preg_match('/\b(one|two|three|four|five)\s*(?:-|\s)*(?:bed|bedroom)/i', $q, $m)) {
            $minBeds = $wordNums[strtolower($m[1])] ?? null;
        }

        $propertyType = null;
        if (preg_match('/\b(commercial|office|retail|warehouse|industrial)\b/i', $q)) {
            $propertyType = 'Commercial';
        } elseif (preg_match('/\b(house|home)\b/i', $q)) {
            $propertyType = 'House';
        } elseif (preg_match('/\b(apartment|flat|cottage|studio)\b/i', $q)) {
            $propertyType = 'Apartment';
        } elseif (preg_match('/\b(townhouse|cluster)\b/i', $q)) {
            $propertyType = 'Townhouse';
        }

        $amenities = [];
        if (preg_match('/\b(borehole|water)\b/i', $q)) {
            $amenities[] = 'water';
        }
        if (preg_match('/\b(solar|power|inverter|generator)\b/i', $q)) {
            $amenities[] = 'solar';
        }
        if (preg_match('/\b(parking|garage|carport)\b/i', $q)) {
            $amenities[] = 'parking';
        }
        if (preg_match('/\b(fibre|fiber|wifi|internet)\b/i', $q)) {
            $amenities[] = 'fibre';
        }

        return [
            'suburbs' => $suburbs,
            'maxPrice' => $maxPrice,
            'minBeds' => $minBeds,
            'propertyType' => $propertyType,
            'amenities' => $amenities,
        ];
    }

    private static function tryExternalCriteriaExtraction(string $provider, string $apiKey, string $query): ?array
    {
        // Safe optional hook: only runs if AI_API_KEY is explicitly configured in server .env
        if (!function_exists('curl_init')) {
            return null;
        }
        try {
            if ($provider === 'openai') {
                $ch = curl_init('https://api.openai.com/v1/chat/completions');
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_TIMEOUT => 5,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json',
                        'Authorization: Bearer ' . $apiKey,
                    ],
                    CURLOPT_POSTFIELDS => json_encode([
                        'model' => Env::get('AI_MODEL', 'gpt-4o-mini'),
                        'temperature' => 0,
                        'response_format' => ['type' => 'json_object'],
                        'messages' => [
                            ['role' => 'system', 'content' => 'Extract search criteria as JSON with keys: suburbs (string[]), maxPrice (int|null), minBeds (int|null), propertyType (House|Apartment|Townhouse|Commercial|null), amenities (subset of [water,solar,parking,fibre]). Never invent properties.'],
                            ['role' => 'user', 'content' => $query],
                        ],
                    ]),
                ]);
                $res = curl_exec($ch);
                curl_close($ch);
                if (is_string($res)) {
                    $json = json_decode($res, true);
                    $content = $json['choices'][0]['message']['content'] ?? '';
                    $parsed = json_decode((string)$content, true);
                    return is_array($parsed) ? $parsed : null;
                }
            }
        } catch (Throwable) {
            return null;
        }
        return null;
    }

    /**
     * Listing Assistant: composes a professional description strictly from advertiser-supplied fields.
     * Never invents facilities, dimensions, utilities, security, or ownership status.
     */
    public static function generateListingDescription(array $input): array
    {
        $title = trim((string)($input['title'] ?? ''));
        $type = trim((string)($input['type'] ?? 'property'));
        $category = trim((string)($input['category'] ?? 'Residential'));
        $suburb = trim((string)($input['suburb'] ?? ''));
        $city = trim((string)($input['city'] ?? 'Harare'));
        $beds = (int)($input['beds'] ?? 0);
        $baths = (int)($input['baths'] ?? 0);
        $sqm = (float)($input['areaSqm'] ?? 0);
        $parking = (int)($input['parking'] ?? 0);
        $water = trim((string)($input['water'] ?? ''));
        $power = trim((string)($input['power'] ?? ''));
        $security = trim((string)($input['security'] ?? ''));
        $amenities = is_array($input['amenities'] ?? null) ? array_filter($input['amenities']) : [];

        $sentences = [];
        $head = $title !== '' ? $title : "Available {$type}";
        $loc = $suburb !== '' ? "{$suburb}, {$city}" : $city;
        $sentences[] = "{$head} located in {$loc}.";

        $specs = [];
        if ($category === 'Commercial') {
            if ($sqm > 0) $specs[] = "{$sqm} m² floor area";
            if ($baths > 0) $specs[] = "{$baths} restroom(s)";
            if ($parking > 0) $specs[] = "{$parking} parking bay(s)";
            if ($specs) {
                $sentences[] = "This commercial {$type} offers " . implode(', ', $specs) . '.';
            }
        } else {
            if ($beds > 0) $specs[] = "{$beds} bedroom(s)";
            if ($baths > 0) $specs[] = "{$baths} bathroom(s)";
            if ($sqm > 0) $specs[] = "{$sqm} m² floor area";
            if ($parking > 0) $specs[] = "{$parking} parking bay(s)";
            if ($specs) {
                $sentences[] = "This residential {$type} features " . implode(', ', $specs) . '.';
            }
        }

        $utils = [];
        if ($water !== '') $utils[] = "water supply ({$water})";
        if ($power !== '') $utils[] = "power ({$power})";
        if ($security !== '') $utils[] = "security ({$security})";
        if ($utils) {
            $sentences[] = 'Supplied utility and security details include ' . implode('; ', $utils) . '.';
        }

        if ($amenities) {
            $sentences[] = 'Listed amenities: ' . implode(', ', $amenities) . '.';
        }

        $sentences[] = 'Direct enquiry and $0-fee viewing scheduling are available through RentLink ZW.';

        return [
            'engine' => 'rule-based',
            'description' => implode(' ', $sentences),
            'disclaimer' => 'Generated strictly from the details you supplied. Please review and approve before saving.',
        ];
    }
}
