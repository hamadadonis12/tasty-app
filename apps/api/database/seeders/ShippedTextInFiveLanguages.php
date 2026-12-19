<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Support\Facades\DB;

/**
 * Lingala, Swahili and Tshiluba for the text TastyLife ships with: the help
 * articles, cuisines, tags and loyalty tiers (machine-drafted with the rest
 * of those translations; to be reviewed by native speakers). Fills only an
 * empty column, so nothing an administrator wrote is replaced. Called by the
 * migration that added the columns and by ReferenceDataSeeder.
 */
final class ShippedTextInFiveLanguages
{
    public static function apply(): void
    {
        foreach (self::ARTICLES as $slug => $byLanguage) {
            foreach ($byLanguage as $language => [$title, $body]) {
                DB::table('help_articles')->where('slug', $slug)->whereNull("title_{$language}")
                    ->update(["title_{$language}" => $title, "body_{$language}" => $body]);
            }
        }

        foreach (['cuisines' => self::CUISINES, 'tags' => self::TAGS, 'loyalty_tiers' => self::TIERS] as $table => $names) {
            foreach ($names as $code => [$ln, $sw, $lua]) {
                foreach (['ln' => $ln, 'sw' => $sw, 'lua' => $lua] as $language => $name) {
                    DB::table($table)->where('code', $code)->whereNull("name_{$language}")->update(["name_{$language}" => $name]);
                }
            }
        }
    }

    /** @var array<string, array<string, array{string, string}>> slug => language => [title, body] */
    private const ARTICLES = [
        'track-my-order' => ['ln' => ['Ndenge nini nakoki kolanda commande na ngai?', 'Ntango commande na yo ezali na nzela ezali likolo ya onglet Ba commande, pe na barre likolo ya ba onglet. Finá yango mpo olanda yango na ntango ndenge restaurant pe livreur bazali kosala.'], 'sw' => ['Ninawezaje kufuatilia oda yangu?', 'Oda yako ikiwa njiani iko juu ya kichupo cha Oda, na kwenye upau juu ya vichupo. Igonge kuifuatilia moja kwa moja mgahawa na dereva wanapoendelea.'], 'lua' => ['Ndi mua kulonda commande wanyi munyi?', 'Pikala commande webe udi mu njila udi kulu kua onglet Ma commande, ne mu barre udi kulu kua ma onglet. Umufinye bua kumulonda mu tshikondo atshi bu mudi restaurant ne livreur benza.']],
        'handover-code' => ['ln' => ['Code ya kozwa commande ezali nini?', 'Soki livreur azwi commande na yo, suivi ekolakisa "Lakisa code na ngai". Tangela livreur code yango na porte na yo. Kosenga code ya sika ekoboya oyo ya kala.'], 'sw' => ['Msimbo wa kupokea ni nini?', 'Dereva akishachukua oda yako, ufuatiliaji unaonyesha "Onyesha msimbo wangu". Msomee dereva msimbo mlangoni kwako. Kuomba mpya kunasimamisha wa zamani.'], 'lua' => ['Code wa kuangata commande ntshinyi?', 'Pikala livreur wangata commande webe, dilonda nedileje "Leja code wanyi". Balela livreur code ku tshiibi tshiebe. Kulomba mupiamupia kudi kujikija wa kale.']],
        'mobile-money' => ['ln' => ['Ndenge nini nakoki kofuta?', 'Kofuta elakisaka ba ndenge ya kofuta oyo esalaka mpo na commande na yo. Okoki ntango nyonso kofuta na mbongo: na livreur ntango commande na yo ekomi, to na guichet ntango ozwi yango. Mobile money (M-Pesa, Orange Money, Airtel Money) emonanaka na ntango ya kofuta kaka esika ezali; commande ya mobile money ekendaka na restaurant soki efutami.'], 'sw' => ['Ninawezaje kulipa?', 'Ukurasa wa malipo unaonyesha njia za kulipa zinazofanya kazi kwa oda yako. Unaweza kulipa kwa pesa taslimu kila wakati: kwa dereva oda yako ikifika, au kaunta unapoichukua. Pesa kwa simu (M-Pesa, Orange Money, Airtel Money) inaonyeshwa wakati wa kulipa pale tu inapopatikana; oda ya pesa kwa simu inaenda mgahawani ikishalipwa.'], 'lua' => ['Ndi mua kufuta munyi?', 'Kufuta kudi kuleja mishindu ya kufuta idi yenza mudimu bua commande webe. Udi mua kufuta ne makuta misangu yonso: kudi livreur pikala commande webe mufike, anyi ku guichet paudi umuangata. Mobile money (M-Pesa, Orange Money, Airtel Money) udi umueka pa kufuta anu muaba udiye; commande wa mobile money udi uya ku restaurant pikala mufutibue.']],
        'cancel-order' => ['ln' => ['Nakoki kolongola commande na ngai?', 'Ee, na page ya commande, kino restaurant endimi yango. Commande ya nsima ekoki kolongolama kino etindami na restaurant. Nsima na yango, senga lisalisi na commande na Lisalisi & support.'], 'sw' => ['Je, naweza kughairi oda yangu?', 'Ndiyo, kutoka ukurasa wa oda, hadi mgahawa uikubali. Oda ya baadaye inaweza kughairiwa hadi itumwe mgahawani. Baada ya hapo, omba msaada kwenye oda kupitia Msaada.'], 'lua' => ['Ndi mua kuumbusha commande wanyi anyi?', 'Eyowa, mu page wa commande, too ne pikala restaurant umuitaba. Commande wa pashishe udi mua kuumbushibua too ne pikala mutumina ku restaurant. Pashishe, lomba diambuluisha ku commande mu Diambuluisha & support.']],
        'refunds' => ['ln' => ['Kozongisa mbongo esalemaka ndenge nini?', 'Soki commande elongolami liboso ekoma epai na yo, ofutaka yango te. Ofutaki na mbongo: eloko ya kozongisa ezali te. Ofutaki na mobile money: kozongisa ebandaka yango moko pe ezongaka na nimero oyo efutaki. Ba points osalelaki ezongisamaka. Soki mbongo ekomi te nsima ya mikolo 7, tindela biso message elongo na référence ya commande na yo.'], 'sw' => ['Marejesho ya pesa yanafanyaje kazi?', 'Oda ikighairiwa kabla ya kukufikia, huilipii. Ulilipa kwa pesa taslimu: hakuna cha kurudisha. Ulilipa kwa pesa kwa simu: marejesho yanaanza yenyewe na kurudi kwenye namba iliyolipa. Pointi ulizotumia zinarudishwa. Marejesho yasipofika baada ya siku 7, tutumie ujumbe ukiwa na namba ya oda yako.'], 'lua' => ['Dipingaja dia makuta didi dienzeka munyi?', 'Pikala commande muyumbushibue kumpala kua kufika kudi wewe, kuena umufuta to. Wakafuta ne makuta: kakuena tshia kupingaja to. Wakafuta ne mobile money: dipingaja didi ditanta diodi nkayadi ne dipingana ku nimero uvua mufute. Ma points auvua muenze nawu mudimu adi apingana. Pikala makuta kaayi mafike kunyima kua matuku 7, tutumine message ne référence wa commande webe.']],
        'order-problem' => ['ln' => ['Likambo moko ezali mabe na commande na ngai', 'Fungola Lisalisi & support pe finá Tindela biso message. Pona commande, loba nini esalemaki mabe pe tinda. Okozwa référence ya mosenge, pe eyano na biso ekomonana na Ba mosenge na ngai pe lokola nsango.'], 'sw' => ['Kuna tatizo na oda yangu', 'Fungua Msaada na ugonge Tutumie ujumbe. Chagua oda, sema kilichoharibika na utume. Utapata namba ya ombi, na jibu letu litaonekana chini ya Maombi yangu na kama arifa.'], 'lua' => ['Tshintu kampanda katshiena bimpe mu commande wanyi', 'Bulula Diambuluisha & support ne finya Tutumine message. Sungula commande, amba tshiakenzeka bibi ne tuma. Neupete référence wa dilomba, ne diandamuna dietu nedimueke mu Malomba anyi ne bu lumu.']],
        'pick-up' => ['ln' => ['Nakoki kozwa commande na ngai ngai moko?', 'Ee, esika restaurant epesi yango: pona Kozwa yo moko na ntango ya kofuta. Frais ya livraison ezali te. Bakoyebisa yo ntango ebongi; lakisa référence ya commande na guichet.'], 'sw' => ['Je, naweza kuchukua oda yangu mwenyewe?', 'Ndiyo, pale mgahawa unapotoa huduma hiyo: chagua Chukua mwenyewe wakati wa kulipa. Hakuna ada ya usafirishaji. Utaambiwa ikiwa tayari; onyesha namba ya oda yako kaunta.'], 'lua' => ['Ndi mua kuangata commande wanyi nkayanyi anyi?', 'Eyowa, muaba udi restaurant ufila bualu ebu: sungula Kuangata nkayebe pa kufuta. Kakuena frais a livraison to. Nebakumanyishe pikala mulongolola; leja référence wa commande webe ku guichet.']],
        'order-for-later' => ['ln' => ['Nakoki kosomba mpo na nsima?', 'Ee: na ntango ya kofuta pona Tia yango mpo na nsima pe pona ngonga. Commande etindamaka na restaurant moke liboso ya ngonga wana, pe okoki kolongola yango kino wana.'], 'sw' => ['Je, naweza kuagiza kwa baadaye?', 'Ndiyo: wakati wa kulipa chagua Panga kwa baadaye na uchague wakati. Oda inatumwa mgahawani muda mfupi kabla ya wakati huo, na unaweza kuighairi hadi hapo.'], 'lua' => ['Ndi mua kusumba bua pashishe anyi?', 'Eyowa: pa kufuta sungula Teka bua pashishe ne sungula dîba. Commande udi utumibua ku restaurant kakese kumpala kua dîba adi, ne udi mua kumuumbusha too ne pa tshikondo atshi.']],
        'my-account' => ['ln' => ['Ndenge nini nakoki kobongola ba sango na ngai to kolongola compte na ngai?', 'Fungola Profil, nsima Ba sango na ngai mpo obongola kombo pe email. Nimero na yo ya telefone ezali ndenge okotaka, yango wana tindela biso message mpo obongola yango. Longola compte na ngai ezali na suka ya Profil pe na Paramètres.'], 'sw' => ['Ninawezaje kubadilisha taarifa zangu au kufuta akaunti yangu?', 'Fungua Wasifu, kisha Taarifa binafsi kubadilisha jina na barua pepe. Namba yako ya simu ndiyo unayoingilia, kwa hiyo tutumie ujumbe kuibadilisha. Futa akaunti yangu iko mwisho wa Wasifu na kwenye Mipangilio.'], 'lua' => ['Ndi mua kushintulula malu anyi anyi kuumbusha compte wanyi munyi?', 'Bulula Profil, pashishe Malu anyi bua kushintulula dîna ne email. Nimero webe wa telefone ke udi ubuela nawu, nunku tutumine message bua kuushintulula. Umbusha compte wanyi udi ku ndekelu kua Profil ne mu Paramètres.']],
    ];

    /** code => [Lingala, Swahili, Tshiluba] */
    private const CUISINES = [
        'congolese' => ['Ya Congo', 'Kikongomani', 'Bia ku Congo'],
        'grill' => ['Ya kotumba', 'Choma', 'Bia kuocha'],
        'burgers' => ['Burger', 'Baga', 'Burger'],
        'pizza' => ['Pizza', 'Piza', 'Pizza'],
        'chicken' => ['Nsoso', 'Kuku', 'Nzolu'],
        'seafood' => ['Mbisi ya mai', 'Vyakula vya baharini', 'Bia mu mâyi'],
        'lebanese' => ['Ya Liban', 'Kilebanoni', 'Bia ku Liban'],
        'indian' => ['Ya Inde', 'Kihindi', 'Bia ku Inde'],
        'chinese' => ['Ya Chine', 'Kichina', 'Bia ku Chine'],
        'breakfast' => ['Bilei ya ntongo', 'Kifungua kinywa', 'Biakudia bia dinda'],
        'desserts' => ['Desserts', 'Vitindamlo', 'Desserts'],
        'drinks' => ['Masanga', 'Vinywaji', 'Bia kunua'],
        'shawarma' => ['Shawarma', 'Shawarma', 'Shawarma'],
        'salads' => ['Salade', 'Saladi', 'Salade'],
        'crepes' => ['Crêpes & gaufres', 'Krepe na wafeli', 'Crêpes ne gaufres'],
        'italian' => ['Ya Italie', 'Kiitaliano', 'Bia ku Italie'],
        'asian' => ['Ya Asie', 'Kiasia', 'Bia ku Asie'],
        'cafe' => ['Café', 'Mkahawa', 'Café'],
    ];

    private const TAGS = [
        'family-friendly' => ['Mpo na libota', 'Kwa familia', 'Bua dîku'],
        'late-night' => ['Butu', 'Usiku wa manane', 'Butuku'],
        'quick-bite' => ['Bilei ya mbangu', 'Kitafunio cha haraka', 'Biakudia bia lubilu'],
        'healthy' => ['Ya bokolongono', 'Chakula bora', 'Bia bukole bua mubidi'],
        'local-favourite' => ['Oyo bato ya mboka balingaka', 'Kipendwa cha wenyeji', 'Tshisua tshia bena muaba'],
        'halal' => ['Halal', 'Halal', 'Halal'],
        'spicy' => ['Pilipili', 'Pilipili', 'Mulunga'],
        'comfort' => ['Bilei ya kosepelisa', 'Chakula cha faraja', 'Bia disanka'],
        'cheap-eats' => ['Bilei ya talo moke', 'Vyakula vya bei nafuu', 'Biakudia bia mushinga mutoke'],
        'date-night' => ['Mpokwa ya bolingo', 'Usiku wa wapenzi', 'Butuku bua dinanga'],
    ];

    private const TIERS = [
        'bronze' => ['Bronze', 'Shaba', 'Bronze'],
        'silver' => ['Argent', 'Fedha', 'Argent'],
        'gold' => ['Wolo', 'Dhahabu', 'Or'],
    ];
}
