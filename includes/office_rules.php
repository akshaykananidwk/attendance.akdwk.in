<?php
/**
 * Office rules & policy shown to every staff member (in their language) and accepted with one click.
 * The admin can edit the text (Admin → Office Rules); any change makes a new version that staff accept again.
 */

function office_rules_default(): array
{
    return [
        'en' => [
            'To take leave, you must enter it on the website at least 2 days in advance.',
            'For an emergency or medical reason, a medical certificate is compulsory.',
            'If leave is not informed in advance and no medical certificate is given, 2 days\' salary will be cut for 1 day of absence.',
            'After removing your mobile from charging, switching off the charger is compulsory.',
            'Leaving without switching it off will cut half a day\'s salary.',
            'If you need to leave early, you must inform the office group 1 day before.',
            'While office work is running, you may not leave without finishing it. If you leave work incomplete, that day\'s attendance will not be counted.',
            'Playing games, using social media or chatting on the mobile during work or at a site is strictly prohibited.',
            'Anyone caught doing this will lose half a day\'s salary.',
            'No personal withdrawal / advance of any kind will be given.',
            'In a medical emergency, payment will be made directly to the hospital.',
            'To leave the job or resign, at least 1 month\'s notice is compulsory.',
            'Without advance notice, the last month\'s salary will not be paid.',
            'Salary of all employees is paid every month between the 1st and the 10th.',
        ],
        'gu' => [
            'રજા લેવાની હોય તો ઓછામાં ઓછા 2 દિવસ પહેલાં વેબસાઇટમાં એન્ટ્રી કરવી ફરજિયાત રહેશે.',
            'ઈમરજન્સી અથવા મેડિકલ કારણ હોય તો મેડિકલ સર્ટિફિકેટ આપવું ફરજિયાત રહેશે.',
            'અગાઉથી રજાની જાણ નહીં કરવામાં આવે અને મેડિકલ સર્ટિફિકેટ નહીં આપવામાં આવે, તો 1 દિવસની ગેરહાજરી બદલ 2 દિવસની સેલેરી કપાશે.',
            'મોબાઈલ ચાર્જિંગમાંથી કાઢ્યા પછી ચાર્જરની સ્વીચ બંધ કરવી ફરજિયાત રહેશે.',
            'સ્વીચ બંધ કર્યા વગર જવાથી અડધા દિવસનો પગાર કપાશે.',
            'વહેલું જવાનું હોય તો 1 દિવસ પહેલાં ઓફિસ ગ્રુપમાં જાણ કરવી ફરજિયાત રહેશે.',
            'ઓફિસમાં કામ ચાલુ હોય ત્યારે કામ પૂર્ણ કર્યા વગર જઈ શકાશે નહીં. કામ અધૂરું મૂકી જવાથી તે દિવસની હાજરી માન્ય ગણાશે નહીં.',
            'કામ દરમિયાન અથવા સાઇટ પર મોબાઈલમાં ગેમ રમવી, સોશિયલ મીડિયા વાપરવું અથવા ચેટિંગ કરવું કડક મનાઈ છે.',
            'આવી પ્રવૃત્તિ કરતાં ઝડપાશે તો અડધા દિવસનો પગાર કપાશે.',
            'કોઈપણ પ્રકારનો વ્યક્તિગત ઉપાડ / એડવાન્સ આપવામાં આવશે નહીં.',
            'મેડિકલ ઈમરજન્સી હોય તો હોસ્પિટલમાં સીધી ચુકવણી કરવામાં આવશે.',
            'નોકરી છોડવી હોય અથવા રાજીનામું આપવું હોય તો ઓછામાં ઓછું 1 મહિના પહેલાં જાણ કરવી ફરજિયાત રહેશે.',
            'અગાઉથી જાણ નહીં કરવામાં આવે તો છેલ્લા મહિનાની સેલેરી આપવામાં આવશે નહીં.',
            'તમામ કર્મચારીઓની સેલેરી દર મહિને 1 થી 10 તારીખ વચ્ચે આપવામાં આવશે.',
        ],
        'hi' => [
            'छुट्टी लेनी हो तो कम से कम 2 दिन पहले वेबसाइट में एंट्री करना अनिवार्य होगा।',
            'इमरजेंसी या मेडिकल कारण हो तो मेडिकल सर्टिफिकेट देना अनिवार्य होगा।',
            'पहले से छुट्टी की सूचना नहीं दी गई और मेडिकल सर्टिफिकेट नहीं दिया गया, तो 1 दिन की गैरहाज़िरी पर 2 दिन की सैलरी कटेगी।',
            'मोबाइल को चार्जिंग से निकालने के बाद चार्जर का स्विच बंद करना अनिवार्य होगा।',
            'स्विच बंद किए बिना जाने पर आधे दिन का वेतन कटेगा।',
            'जल्दी जाना हो तो 1 दिन पहले ऑफिस ग्रुप में सूचना देना अनिवार्य होगा।',
            'ऑफिस में काम चल रहा हो तब काम पूरा किए बिना नहीं जा सकते। काम अधूरा छोड़कर जाने पर उस दिन की हाज़िरी मान्य नहीं होगी।',
            'काम के दौरान या साइट पर मोबाइल में गेम खेलना, सोशल मीडिया चलाना या चैटिंग करना सख्त मना है।',
            'ऐसा करते पकड़े जाने पर आधे दिन का वेतन कटेगा।',
            'किसी भी प्रकार का व्यक्तिगत उपाड़ / एडवांस नहीं दिया जाएगा।',
            'मेडिकल इमरजेंसी में अस्पताल को सीधा भुगतान किया जाएगा।',
            'नौकरी छोड़नी हो या इस्तीफा देना हो तो कम से कम 1 महीना पहले सूचना देना अनिवार्य होगा।',
            'पहले से सूचना नहीं दी गई तो आखिरी महीने की सैलरी नहीं दी जाएगी।',
            'सभी कर्मचारियों की सैलरी हर महीने 1 से 10 तारीख के बीच दी जाएगी।',
        ],
    ];
}

function office_rules_footer(): array
{
    return [
        'en' => 'Following all the above rules is compulsory for every employee.',
        'gu' => 'ઉપરના તમામ નિયમોનું પાલન દરેક કર્મચારી માટે ફરજિયાત રહેશે.',
        'hi' => 'ऊपर के सभी नियमों का पालन हर कर्मचारी के लिए अनिवार्य होगा।',
    ];
}

/** ['en'=>[...], 'gu'=>[...], 'hi'=>[...]] — saved text if the admin edited it, otherwise the default. */
function office_rules(mysqli $conn): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $rules = office_rules_default();
    if (db_column_exists($conn, 'settings', 'office_rules')) {
        $r = $conn->query('SELECT office_rules FROM settings LIMIT 1');
        $j = $r ? json_decode((string) ($r->fetch_row()[0] ?? ''), true) : null;
        if (is_array($j) && !empty($j['en']) && is_array($j['en'])) {
            foreach (array_keys(i18n_langs()) as $l) {
                $rules[$l] = array_values(array_filter(array_map('strval', (array) ($j[$l] ?? [])), static fn ($x) => trim($x) !== '')) ?: $j['en'];
            }
        }
    }

    return $cache = $rules;
}

/** Rules in one language (falls back to English line by line). */
function office_rules_for(mysqli $conn, ?string $lang = null): array
{
    $all = office_rules($conn);
    $lang = $lang ?? i18n_lang();
    $out = [];
    foreach ($all['en'] as $i => $en) {
        $out[] = $all[$lang][$i] ?? $en;
    }

    return $out;
}

function office_rules_version(mysqli $conn): string
{
    return substr(sha1(json_encode(office_rules($conn), JSON_UNESCAPED_UNICODE)), 0, 12);
}

function office_rules_ready(mysqli $conn): bool
{
    static $ok = null;

    return $ok ??= (function () use ($conn): bool {
        $r = @$conn->query("SHOW TABLES LIKE 'policy_acceptances'");

        return $r && $r->num_rows > 0;
    })();
}

/** When the user accepted the current rules (null = not yet). */
function office_rules_accepted_at(mysqli $conn, int $userId): ?string
{
    if (!office_rules_ready($conn)) {
        return null;
    }
    $v = office_rules_version($conn);
    $st = $conn->prepare('SELECT accepted_at FROM policy_acceptances WHERE user_id = ? AND version = ?');
    $st->bind_param('is', $userId, $v);
    $st->execute();
    $at = $st->get_result()->fetch_row()[0] ?? null;
    $st->close();

    return $at;
}

function office_rules_accept(mysqli $conn, int $userId, int $companyId): void
{
    if (!office_rules_ready($conn)) {
        return;
    }
    $v = office_rules_version($conn);
    $now = date('Y-m-d H:i:s');
    $lang = i18n_lang();
    $ip = function_exists('get_request_ip') ? get_request_ip() : '';
    $st = $conn->prepare('INSERT IGNORE INTO policy_acceptances (user_id, company_id, version, lang, accepted_at, ip) VALUES (?, ?, ?, ?, ?, ?)');
    $st->bind_param('iissss', $userId, $companyId, $v, $lang, $now, $ip);
    $st->execute();
    $st->close();
    write_audit_log($conn, 'rules.accept', "user={$userId} version={$v} lang={$lang}", 'user', (string) $userId);
}
