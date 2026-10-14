# Changelog

Όλες οι σημαντικές αλλαγές στο έργο θα καταγράφονται σε αυτό το αρχείο.
Η μορφοποίηση βασίζεται στο [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [1.1.14] - 2026-10-13
### Προστέθηκαν (Added)
- **Ειδοποίηση για φόρους.** Αν το WooCommerce έχει ενεργούς φόρους αλλά «Prices entered with tax = όχι», οι ρυθμίσεις του plugin δείχνουν προειδοποίηση: το Skroutz στέλνει ποσά με ΦΠΑ και το WooCommerce θα πρόσθετε ΦΠΑ από πάνω, οπότε τα σύνολα βγαίνουν μεγαλύτερα από του Skroutz (στη δοκιμή 56,64 € αντί 45,65 €). Προστέθηκε και σχετικό FAQ.

## [1.1.13] - 2026-10-13
### Διορθώθηκαν (Fixed)
- **Σωστό σύνολο όταν το κατάστημα έχει ενεργούς φόρους.** Το WooCommerce αντιμετωπίζει τις αρνητικές γραμμές «Skroutz Commission» / «Other Skroutz Fees» σαν έκπτωση και μειώνει με αυτές το ΦΠΑ (ό,τι κι αν είναι το tax status της γραμμής), οπότε με τιμές με ΦΠΑ το σύνολο έβγαινε μικρότερο (π.χ. −0,97 € για προμήθεια 4,05 €). Ο φόρος αυτών των γραμμών (και του κόστους μεταφορικών) αφαιρείται πλέον ξανά και οι γραμμές φόρου και τα σύνολα ξαναχτίζονται με `update_taxes()` και `calculate_totals( false )` (νέα μέθοδος `settle_skroutz_taxes()`). Χωρίς ενεργούς φόρους δεν αλλάζει τίποτα.

## [1.1.12] - 2026-10-13
### Διορθώθηκαν (Fixed)
- **Σημαία express.** Το Skroutz στέλνει το πεδίο `express`, ενώ ο κώδικας διάβαζε `express_delivery` (που δεν υπάρχει στο payload), οπότε το σήμα «Express delivery» δεν εμφανιζόταν ποτέ. Διαβάζονται πλέον και τα δύο ονόματα.

## [1.1.11] - 2026-10-13
### Διορθώθηκαν (Fixed)
- **Διπλές παραγγελίες από επαναλήψεις webhook.** Το Skroutz ξαναστέλνει ένα webhook έως 4 φορές μέσα σε 20 λεπτά αν δεν πάρει 200 (και ο έμπορος μπορεί να το ξαναστείλει χειροκίνητα). Αν δύο παραδόσεις της ίδιας παραγγελίας επικαλύπτονταν, και οι δύο έβρισκαν «δεν υπάρχει παραγγελία» και δημιουργούσαν δύο παραγγελίες (με διπλή μείωση αποθέματος). Τώρα υπάρχει κλείδωμα ανά κωδικό παραγγελίας (ατομικό `INSERT IGNORE` στον πίνακα options, λήγει μετά από 120 δευτ. αν κάποιο request πεθάνει)· η δεύτερη παράδοση παίρνει HTTP 409 και το Skroutz την ξαναδοκιμάζει λίγο αργότερα.
- **Παλιά webhooks δεν γυρνούν την παραγγελία πίσω.** Αποθηκεύεται το `event_time` του τελευταίου γεγονότος (`_skroutz_last_event_ts`)· webhook με παλαιότερο `event_time` αγνοείται (απάντηση 200 ώστε να σταματήσουν οι επαναλήψεις). Πριν, ένα καθυστερημένο `new` μετά από `canceled` μπορούσε να ξαναπάρει το απόθεμα ακυρωμένης παραγγελίας.
- **Δεν πειράζονται παραγγελίες που έκλεισε ο έμπορος.** Refunded: δεν αλλάζει τίποτα (μόνο ακύρωση/απόρριψη/λήξη από το Skroutz αποκαθιστά απόθεμα). Cancelled: εφαρμόζεται μόνο ακύρωση/απόρριψη/λήξη, όχι accepted/dispatched/delivered που θα ξαναπαίρνανε απόθεμα. Completed: δεν γυρνά πίσω από new/accepted/ready.
- **Παραλλαγές προϊόντων.** Το Skroutz στέλνει `shop_variation_uid` για προϊόντα με μέγεθος· το plugin το αγνοούσε και έβρισκε μόνο το γονικό προϊόν. Τώρα, όταν υπάρχει, αναζητείται πρώτα η παραλλαγή (SKU / ID / Custom Meta ανάλογα με τη ρύθμιση, μόνο μεταξύ παραλλαγών) και ελέγχεται ότι ανήκει στο προϊόν του `shop_uid`. Αν δεν βρεθεί ή δεν ταιριάζει, ισχύει η παλιά αντιστοίχιση (με προειδοποίηση στο log όταν ταιριάζει «variable» γονικό).

### Προστέθηκαν (Added)
- **Στοιχεία τιμολογίου από το Skroutz.** Όταν ο πελάτης ζητά τιμολόγιο, το plugin διαβάζει τα `invoice_details` και τον τύπο παραστατικού (`invoice_document`: receipt, invoice, invoice_39a, invoice_vies). Τα στοιχεία αποθηκεύονται με τα **ίδια meta keys** που χρησιμοποιούν τα plugins Codihi Checkout Invoice και Codihi myDATA (`_billing_document_type`, `_billing_vat`, `_billing_tax_office`, `_billing_activity`), οπότε μια παραγγελία Skroutz μπορεί να τιμολογηθεί και να σταλεί στο myDATA όπως μια κανονική B2B παραγγελία. Υπάρχουσες τιμές δεν αντικαθίστανται ποτέ. Σε **νέα** παραγγελία, η εταιρεία και η διεύθυνση τιμολόγησης (billing) παίρνονται από τα στοιχεία τιμολογίου, ενώ η διεύθυνση αποστολής μένει η διεύθυνση παράδοσης του πελάτη. Προστίθεται σημείωση παραγγελίας· για `invoice_vies` υπενθυμίζεται ότι η χώρα τιμολόγησης δεν στέλνεται από το Skroutz και ορίστηκε Ελλάδα· για εξαίρεση ΦΠΑ (39α) αποθηκεύεται `_skroutz_vat_exclusion`. Το πλαίσιο «Skroutz Marketplace» στην παραγγελία δείχνει πλέον παραστατικό, εταιρεία, ΑΦΜ και ΔΟΥ.
- Ελληνική μετάφραση: προστέθηκαν τα νέα κείμενα (.po/.mo).
- **Μεταφορικά.** Για παραγγελίες που στέλνει ο ίδιος ο έμπορος (FBM) το Skroutz στέλνει `shipping_cost`. Σε νέα παραγγελία προστίθεται ως γραμμή αποστολής «Skroutz Marketplace shipping» (αν υπάρχει ήδη γραμμή αποστολής, π.χ. από τις «Προεπιλογές παραγγελίας» της Pro, παίρνει το ποσό αυτή και δεν προστίθεται δεύτερη), ώστε το σύνολο να είναι αγαθά + μεταφορικά − προμήθεια − χρεώσεις. Αν το κατάστημα έχει ενεργούς φόρους και το WooCommerce πρόσθετε ΦΠΑ μεταφορικών, αυτός αφαιρείται ώστε το ποσό να μένει όπως το έστειλε το Skroutz (ο υπόλοιπος υπολογισμός φόρων δεν αλλάζει).
- **Courier και πληρωμή.** Σε κάθε webhook αποθηκεύονται: courier, σύνδεσμος voucher, tracking codes, δέματα, προθεσμία αποστολής (`dispatch_until`), λήξη παραγγελίας (`expires_at`), τρόπος πληρωμής και αν πληρώθηκε (`paid_by_user`). Το πλαίσιο «Skroutz Marketplace» τα δείχνει· η προθεσμία αποστολής κοκκινίζει όταν περάσει, και οι αντικαταβολές σημειώνονται «δεν έχει πληρωθεί ακόμα».
- **Χώρα από το Skroutz.** Η διεύθυνση του πελάτη παίρνει τη χώρα από το `country_code` του Skroutz (αν το WooCommerce την γνωρίζει), αντί να είναι πάντα Ελλάδα· χωρίς `country_code` μένει Ελλάδα. Η σημείωση για τα τιμολόγια VIES ενημερώθηκε αντίστοιχα.
- **Κουμπί «Generate new secret»** δίπλα στο Webhook Secret (Connection & Security): δημιουργεί νέο τυχαίο μυστικό. Ζητά επιβεβαίωση, ελέγχει nonce και δικαίωμα `manage_woocommerce`, και υπενθυμίζει να αντιγράψετε το νέο Webhook URL στο Skroutz.

## [1.1.10] - 2026-10-12
### Προστέθηκαν (Added)
- Ελληνική μετάφραση μέσα στο plugin: `languages/codihi-smart-cart-order-sync-for-skroutz-el.po` / `.mo` (112 κείμενα, όλα τα κείμενα του text domain). Φορτώνεται με `load_plugin_textdomain()` στο `init` (+ header `Domain Path: /languages`)· ένα language pack από το translate.wordpress.org, αν υπάρξει, έχει προτεραιότητα. Στο ελληνικό εγχειρίδιο τα ονόματα καρτελών γράφονται πλέον στα ελληνικά (με το αγγλικό σε παρένθεση).

### Άλλαξαν (Changed)
- `readme.txt` (σελίδα WordPress.org): προστέθηκαν 20+ νέες ερωτήσεις στα FAQ (απαιτήσεις, σύνδεση, καταστάσεις, αντιστοίχιση προϊόντων, διπλές παραγγελίες, προμήθειες, email πελάτη, logs, αντιμετώπιση προβλημάτων, HPOS κ.ά.) και ελληνική περιγραφή μέσα στο Description.

## [1.1.9] - 2026-10-12
### Άλλαξαν (Changed)
- i18n: τα κείμενα που ήταν γραμμένα απευθείας στα ελληνικά έγιναν αγγλικά και μεταφράσιμα (text domain `codihi-smart-cart-order-sync-for-skroutz`): κουτί «Skroutz Marketplace» στην παραγγελία, φίλτρο λίστας παραγγελιών (All orders / Skroutz orders only), tooltip της στήλης, ειδοποίηση όταν είναι ενεργή η Pro, τίτλοι υπομενού. Οι ετικέτες καταστάσεων Skroutz (NEW, ACCEPTED…) μαζεύτηκαν στο `state_map()` με `_x( …, 'Skroutz order state' )`. Το εγχειρίδιο και το μενού «Codihi Plugins» κρατούν τον δικό τους διακόπτη ελληνικά/αγγλικά.

## [1.1.8] - 2026-10-12
### Διορθώθηκαν (Fixed)
- **Οι νέες παραγγελίες Skroutz δεν μείωναν το απόθεμα κατά την άφιξή τους.** Το Skroutz δεν στέλνει ποτέ state `new` — μια νέα παραγγελία έρχεται ως `open` (βλ. https://developer.skroutz.gr/smart_cart/orders_webhook/). Το `apply_mapped_status()` δεν αναγνώριζε το `open` και επέστρεφε αμέσως, οπότε η παραγγελία έμενε «Εκκρεμεί πληρωμή», δεν εφαρμοζόταν το mapping του «New» και το απόθεμα μειωνόταν μόνο όταν ερχόταν το webhook `accepted`. Αν αυτό χανόταν, η παραγγελία έμενε μόνιμα χωρίς μείωση. Νέο `Codihi_Skroutz_Free_Webhook::normalize_state()` μετατρέπει το `open` σε `new` (και συγκεντρώνει το Last Mile fix `accepted` + `is_ready_for_dispatch` → `ready`). Ίδια διόρθωση με το Pro 1.4.6.

### Προστέθηκαν (Added)
- State `expired` (η παραγγελία δεν έγινε αποδεκτή εγκαίρως): επαναφέρει το απόθεμα και έχει δική του γραμμή στο Status Mapping (default: Ακυρωμένη).

## [1.1.7] - 2026-10-12
### Διορθώθηκαν (Fixed)
- WordPress.org review «Use wp_enqueue commands»: κανένα CSS δεν τυπώνεται πλέον ως `<style>`. Στο `class-codihi-hub.php` (v1) το `print_menu_icon_css()` στο `admin_head` έγινε `enqueue_assets()` στο `admin_enqueue_scripts`, και το `<style>` της σελίδας Overview μεταφέρθηκε στο `page_css()` (φορτώνεται μόνο αν το v1 δημιούργησε το μενού). Στο `class-codihi-hub-2.php` το `<style>` του Overview μεταφέρθηκε στο `page_css()` και φορτώνεται μόνο στο `toplevel_page_codihi-plugins`· το v2 αφαιρεί πλέον και το νέο hook του v1. Τα αρχεία του hub συγχρονίστηκαν και στα 14 Codihi plugins.

## [1.1.6] - 2026-10-10
### Διορθώθηκαν (Fixed)
- Plugin Check `WordPress.Security.EscapeOutput.OutputNotEscaped` στο `class-codihi-hub-2.php` (γρ. 105–106): το CSS του εικονιδίου μενού δεν τυπώνεται πλέον ως `<style>` με `echo`, αλλά μπαίνει με `wp_register_style()` + `wp_add_inline_style()` στο `admin_enqueue_scripts` (`enqueue_menu_icon_css()` αντί για `print_menu_icon_css()`).
- Status Map: η επιλογή «No Change (Ignore)» αποθηκευόταν ως κενή τιμή, την οποία το webhook ερμήνευε ως «χρήση προεπιλογής» (π.χ. DISPATCHED → Completed). Τώρα αποθηκεύεται ως `none` και τηρείται· όταν δεν υπάρχει αποθηκευμένη τιμή, το dropdown δείχνει την προεπιλογή που πράγματι εφαρμόζεται.
### Άλλαξαν (Changed)
- `readme.txt` (review WordPress.org): η περιγραφή αντιστοιχεί πλέον ακριβώς στον κώδικα — webhook endpoint αντί για «WooCommerce Webhooks», ρητά ότι το απόθεμα δεν αποστέλλεται στο Skroutz, αφαιρέθηκαν οι αβάσιμοι ισχυρισμοί απόδοσης, σωστή διαδρομή ρυθμίσεων (Codihi Plugins → Skroutz Orders), σωστή λεζάντα screenshot.
- `readme.txt` → External services: δηλώνεται και η κλήση του Overview «Codihi Plugins» προς τον κατάλογο του codihi.com (αφαιρέθηκε ο ανακριβής ισχυρισμός ότι το Skroutz είναι η μόνη εξωτερική κλήση).
- User Manual: αφαιρέθηκε η λέξη «Sync»/«συγχρονισμός» από τις ενότητες Αντιστοίχισης και Αποθέματος, και προστέθηκε ότι το απόθεμα δεν στέλνεται πίσω στο Skroutz.
- Ρυθμίσεις: αφαιρέθηκαν όλα τα απενεργοποιημένα πεδία PRO (καρτέλα Defaults, Auto Accept, Auto Pick-up Time, Auto Sync, Order Management, Manual Import, Advanced Webhook Protection, ειδοποίηση custom statuses) και οι helpers `render_pro_locked_row()` / `render_pro_locked_select_row()`. Στη θέση τους μπήκε ένα ενημερωτικό πλαίσιο «Available in Pro» με 6 κάρτες λειτουργιών (έως 3 στήλες, responsive) και ένα κουμπί «Learn more about Pro». Κλείνει με × ανά χρήστη (user meta `codihi_skroutz_free_hide_pro_panel`, nonce-protected link) και ξανανοίγει από το link στην ενότητα 4 του εγχειριδίου· το meta σβήνεται στο uninstall· ό,τι εμφανίζεται στις ρυθμίσεις λειτουργεί πλέον στο Free.
- Το link «Learn more about Pro» οδηγεί πλέον πάντα στη σελίδα της Pro (`/product/codihi-skroutz-smart-cart-api/`). Το `get_pro_upgrade_url()` έψαχνε το προϊόν με τίτλο στη βάση του *πελάτη*, οπότε εκτός codihi.com κατέληγε στην αρχική σελίδα (και ο τίτλος είχε ήδη αλλάξει).
- Το Plugin URI δείχνει στο τρέχον URL του προϊόντος αντί για το παλιό `-lite` που έκανε redirect.
- User Manual: προστέθηκε αγγλική έκδοση. Ανοίγει στα ελληνικά όταν η γλώσσα του χρήστη (`get_user_locale()`) είναι `el*`, αλλιώς στα αγγλικά· διακόπτης «Ελληνικά | English» πάνω δεξιά (`manual_lang`).
- Το Webhook URL έγινε πεδίο (readonly) στην καρτέλα Connection, κάτω από το Webhook Secret που περιέχει, αντί για notice στην κορυφή. Αφαιρέθηκε η ξεπερασμένη σημείωση «Fill in the Webhook Secret below first» (το secret δημιουργείται αυτόματα).
- User Manual: διορθώθηκε ότι μια απορριφθείσα/ακυρωμένη παραγγελία γίνεται πάντα «Ακυρωμένη» — εξαρτάται από το Status Map, ενώ το απόθεμα επιστρέφει σε κάθε περίπτωση.
### Αφαιρέθηκαν (Removed)
- `orders_api.html.md.erb`: αντίγραφο της τεκμηρίωσης του Skroutz API που δεν χρησιμοποιούνταν από το plugin.

## [1.1.5] - 2026-10-08
### Άλλαξαν (Changed)
- Στο Overview του «Codihi Plugins» προστέθηκαν στην αντιστοίχιση προϊόντων τα plugins που θα πωληθούν (AI Product Importer, Quick Edit, Semantic Search, Checkout Invoice, myDATA, Barcode Stock Updater, Product Presentation, Language Switch) (Codihi_Hub_2).

## [1.1.4] - 2026-10-08
### Άλλαξαν (Changed)
- Το μενού «Codihi Plugins» μπήκε ακριβώς κάτω από τα Settings, ώστε να μη δημιουργεί περιττό κενό πριν από το Appearance (Codihi_Hub_2).

## [1.1.3] - 2026-10-08
### Άλλαξαν (Changed)
- Το έγχρωμο εικονίδιο του μενού «Codihi Plugins» φαίνεται πλέον μόνιμα (όχι μόνο στο hover). Το μονόχρωμο μένει από κάτω ως εφεδρικό (Codihi_Hub_2).

## [1.1.2] - 2026-10-08
### Άλλαξαν (Changed)
- Overview «Codihi Plugins»: το έγχρωμο εικονίδιο του μενού εμφανίζεται πλέον σωστά (το WordPress το ξαναέβαφε λευκό), και οι κάρτες των εγκατεστημένων plugins δείχνουν αυτόματα σύνδεσμο προς τη σελίδα ρυθμίσεων του καθενός (Codihi_Hub_2).

## [1.1.1] - 2026-10-08
### Άλλαξαν (Changed)
- Το Overview του «Codihi Plugins» δείχνει πλέον και όλα τα plugins του codihi.com, με τιμή και σύνδεσμο για να τα αποκτήσει ο πελάτης (Codihi_Hub_2).

## [1.1.0] - 2026-10-08
### Άλλαξαν (Changed)
- Η σελίδα ρυθμίσεων «Skroutz Orders» μεταφέρθηκε από το μενού WooCommerce στο κοινό μενού **Codihi Plugins** (ίδιο URL με πριν).

## [1.0.23] - 2026-09-23
### Διορθώθηκαν (Fixed)
- **Η ακύρωση/απόρριψη δεν επέστρεφε το απόθεμα, αν είχε αλλάξει η προεπιλεγμένη αντιστοίχιση κατάστασης.** Το plugin βασιζόταν αποκλειστικά στον μηχανισμό του WooCommerce, και το WooCommerce επαναφέρει απόθεμα **μόνο** στις καταστάσεις `cancelled` και `pending`. Όποιος είχε αντιστοιχίσει το «Απορρίφθηκε»/«Ακυρώθηκε» σε **Επιστροφή χρημάτων (`refunded`)** ή **Απέτυχε (`failed`)** — και οι δύο προσφέρονται στο dropdown — δεν έπαιρνε ποτέ πίσω το απόθεμα. Το ίδιο ίσχυε και για την επιλογή «Καμία αλλαγή».
- Το απόθεμα ρυθμίζεται πλέον **με βάση το state του Skroutz** και εφαρμόζεται τελευταίο ώστε να υπερισχύει. Οι κλήσεις είναι idempotent (σημαία `_order_stock_reduced` ανά παραγγελία), οπότε δεν γίνεται ποτέ διπλή μείωση ή επαναφορά. Αυτό κάνει να ισχύει στην πράξη ό,τι περιγράφει το `readme.txt` από την 1.0.22 για τη διαχείριση αποθέματος μέσω WooCommerce.

## [1.0.22] - 2026-09-20
### Άλλαξαν (Changed)
- `readme.txt`: αφαιρέθηκε κάθε ισχυρισμός για "stock sync" με τη Skroutz (short description, feature bullet, FAQ, ενότητα "External services"). Το review εντόπισε σωστά ότι δεν υπάρχει κώδικας που να στέλνει απόθεμα προς τη Skroutz — το plugin κάνει μόνο `GET /merchants/ecommerce/orders/:code` (επιβεβαιώθηκε: μηδέν stock-change hooks, μηδέν κλήσεις σε stock/product endpoint). Αυτό που πραγματικά συμβαίνει — μείωση/επαναφορά αποθέματος μέσω του **δικού του** μηχανισμού του WooCommerce, όταν μια παραγγελία Skroutz εισάγεται/απορρίπτεται/ακυρώνεται — περιγράφεται τώρα με σαφήνεια και ξεχωριστά από το (ανύπαρκτο) outbound sync. Η ενότητα "External services" περιγράφει πλέον μόνο τη μία πραγματική εξερχόμενη κλήση.

## [1.0.21] - 2026-09-17
### Άλλαξαν (Changed)
- **Μετονομασία του plugin** από "Codihi Skroutz Orders API - Free" σε **"Codihi Smart Cart Order Sync for Skroutz"** — αίτημα του WordPress.org review team: ο όρος "Free" είναι discouraged, και το "Skroutz" έπρεπε να εμφανίζεται σε δομή που δεν υπονοεί συσχέτιση με την ίδια τη Skroutz. Ενημερώθηκαν το `Plugin Name` header, το `Text Domain` (και τα ~110 `__()`/`_e()` strings που το χρησιμοποιούν), ο τίτλος του `readme.txt`, και όλα τα εμφανή strings που αυτο-αναφέρονταν στο plugin (H1 στη σελίδα ρυθμίσεων, admin notice, User Manual, doc comments). Ο φάκελος/κύριο αρχείο **δεν** μετονομάστηκε σε αυτόν τον γύρο — θα ακολουθήσει μαζί με το slug reservation από το WordPress.org.

### Αφαιρέθηκαν (Removed)
- `codihi_skroutz_free_register_custom_statuses()`, `codihi_skroutz_free_add_custom_statuses()` και τα σχετικά stock-transition hooks — μια πλήρως λειτουργική υλοποίηση δημιουργίας custom WooCommerce order status, που δεν είχε UI στη Free έκδοση για να ενεργοποιηθεί, αλλά ΘΑ έτρεχε αν το option `codihi_skroutz_free_status_map_{state}` ήταν `'custom'` (π.χ. υπόλειμμα από downgrade από PRO). Αυτό ακριβώς επεσήμανε το review (AUTOPREREVIEW): "Custom WooCommerce status creation remains implemented but is intentionally blocked as a PRO-only feature". Η δημιουργία custom status είναι πλέον αποκλειστικά στο codebase του PRO plugin· το no-op fallback στο webhook.php για stray `'custom'` τιμές παραμένει ως ασφαλές defensive guard.

### Διορθώθηκαν (Fixed)
- Το tab-switcher script στη σελίδα ρυθμίσεων ήταν raw `<script>` tag τυπωμένο μέσα στο HTML της σελίδας — το WordPress.org Plugin Check το εντοπίζει ως issue. Μετακινήθηκε σε `wp_enqueue_script()` / `wp_add_inline_script()`, φορτώνεται μόνο στη σελίδα ρυθμίσεων του plugin (submitted για WordPress.org review, απάντηση σε AUTOPREREVIEW).

### Αφαιρέθηκαν (Removed)
- Το κλειδωμένο (🔒, `disabled`) option "Create New (Custom) — PRO only" από το dropdown αντιστοίχισης καταστάσεων. Ένα option που δεν μπορεί ποτέ να επιλεγεί είναι ακριβώς το locked-built-in-feature pattern που απαγορεύουν οι Plugin Directory guidelines — το απλό επεξηγηματικό κείμενο για το PRO-only custom-status feature αλλού στη σελίδα παραμένει (επιτρέπεται: αναφορά σε ξεχωριστό plugin, όχι κλειδωμένο UI control).
- Αχρησιμοποίητο `assets/js/admin.js`, υπόλειμμα από το PRO codebase — δεν είχε γίνει ποτέ enqueue και τα δύο AJAX actions του (voucher/invoice handling, manual order import) δεν έχουν αντίστοιχο handler στη Free έκδοση.

### Άλλαξαν (Changed)
- `readme.txt`: αφαιρέθηκε ο ισχυρισμός για "background sync routines" (δεν υπάρχει cron-based sync στη Free έκδοση, μόνο αντίδραση σε εισερχόμενα Skroutz webhooks), αναδιατυπώθηκε το bullet του status-mapping ώστε να μην υπονοεί δημιουργία custom WooCommerce statuses, προστέθηκε δήλωση μη-συσχέτισης με τη Skroutz A.E., και προστέθηκε ενότητα "External services" που τεκμηριώνει τη σύνδεση με το Skroutz API (μαζί με Terms/Privacy links).
- `readme.txt`: το `Contributors` δείχνει πλέον τον πραγματικό λογαριασμό WordPress.org (`panosrekou`) αντί για όνομα που δεν αντιστοιχεί σε λογαριασμό.

## [1.0.20] - 2026-09-15
### Διορθώθηκαν (Fixed)
- Το `Plugin URI` και το `Author URI` στο plugin header ήταν ίδια τιμή (`https://codihi.com`) — το WordPress.org το εντοπίζει ως error, αφού πρέπει να δείχνουν σε διαφορετικές σελίδες (μία για το ίδιο το plugin, μία για τον author). Ενημερώθηκαν σε δύο πραγματικές, ξεχωριστές σελίδες του site: `/product/codihi-skroutz-smart-cart-api-lite/` και `/about-me/`.

## [1.0.19] - 2026-09-15
### Ασφάλεια (Security)
- Σκλήρυνση (defensive escaping/sanitization) σε λίγα read-only φίλτρα λίστας παραγγελιών και σε inputs/outputs της σελίδας ρυθμίσεων — χωρίς αλλαγή συμπεριφοράς.

### Άλλαξαν (Changed)
- Οι ρυθμίσεις **Payment Gateway**, **Shipping**, **User ID** και **Billing Email** (tab "Order Defaults") έγιναν αποκλειστικά χαρακτηριστικά της PRO έκδοσης, με κλειδωμένο badge. Δεν διαβάζονταν ποτέ από τη λογική δημιουργίας παραγγελίας του webhook στη Free έκδοση (σε αντίθεση με το PRO, που τις εφαρμόζει κανονικά) — ο έμπορος τις συμπλήρωνε πιστεύοντας ότι θα εφαρμοστούν, ενώ δεν είχαν καμία επίδραση.
- Tab "Product Matching & Variations" μετονομάστηκε σε "Product Matching".

### Αφαιρέθηκαν (Removed)
- Οι ρυθμίσεις **Variation participation attributes** και **Color/Parent ID** — δεν διαβάζονταν ποτέ πουθενά στη λογική αντιστοίχισης προϊόντων (`find_product_by_skroutz_item()` κ.λπ.), η οποία ταιριάζει αποκλειστικά μέσω SKU/Product ID/Custom Meta/Smart Match. Ίδιο cleanup με το PRO (v1.2.3).

### Διορθώθηκαν (Fixed)
- Παραπλανητικό κείμενο «Ιδιότητες Παραλλαγών» στο User Manual tab, που περιέγραφε ρύθμιση η οποία πλέον δεν υπάρχει. Αντικαταστάθηκε με το ίδιο διορθωμένο κείμενο του PRO (v1.3.1): οι παραλλαγές αντιστοιχίζονται μέσω του δικού τους `shop_uid` ανά παραλλαγή, όχι μέσω attributes.
- Λείπαν σχόλια `translators:` σε strings με placeholders (`_n_noop()` στο κύριο αρχείο, `sprintf()` στις ρυθμίσεις email).
- `readme.txt`: μαλάκωσε η υπερβολική γλώσσα μάρκετινγκ, το Short Description μπήκε κάτω από το όριο 150 χαρακτήρων του WordPress.org, και το "Tested up to" ενημερώθηκε.

## [1.0.18] - 2026-08-11
### Προστέθηκαν (Added)
- **Δήλωση συμβατότητας με HPOS** (High-Performance Order Storage) μέσω `FeaturesUtil::declare_compatibility()`. Χωρίς αυτή, το WooCommerce εμφάνιζε το plugin ως *incompatible* και μπλόκαρε την ενεργοποίηση του HPOS, παρότι ο κώδικας ήταν ήδη HPOS-ready.

### Άλλαξαν (Changed)
- Νέοι helpers `Codihi_Skroutz_Free_Api::ok()` / `error_message()` ώστε μια αποτυχημένη κλήση στο Skroutz (κενό token, timeout, DNS/SSL) να μην μπορεί ποτέ να γίνει Fatal Error — port του αντίστοιχου fix του PRO (v1.2.6), για να μένουν τα δύο codebases ευθυγραμμισμένα.
- Το HPOS-aware URL της παραγγελίας στο email ειδοποίησης μεταφέρθηκε στον helper `Codihi_Skroutz_Free_Admin::get_order_edit_url()` (ίδια συμπεριφορά, ένα σημείο αλήθειας).

## [1.0.17] - 2026-08-10
### Άλλαξαν (Changed)
- Το IP allowlist validation και το replay protection στο εισερχόμενο webhook (νέα χαρακτηριστικά του PRO) εμφανίζονται πλέον ως PRO-only badge στις ρυθμίσεις. Το Free συνεχίζει να προστατεύεται με το βασικό secret token (fail-closed + `hash_equals()`).

## [1.0.16] - 2026-08-10
### Άλλαξαν (Changed)
- Το **"Create New (Custom)"** order status έγινε αποκλειστικά χαρακτηριστικό της PRO έκδοσης. Στη σελίδα ρυθμίσεων εμφανίζεται πλέον κλειδωμένο (🔒) με μήνυμα upsell· η Free έκδοση συνεχίζει να υποστηρίζει mapping σε οποιοδήποτε υπάρχον WooCommerce status.
- Ασφάλεια/συνέπεια: ακόμα κι αν παραμείνει αποθηκευμένη παλιά τιμή `custom` (π.χ. από downgrade), ο κώδικας δεν δημιουργεί πια custom status.

## [1.0.15] - 2026-08-10
### Προστέθηκαν (Added)
- **Auto Complete**: Όταν η κατάσταση μιας Skroutz παραγγελίας γίνεται 'delivered' (παραδόθηκε), το WooCommerce status αλλάζει αυτόματα σε "Ολοκληρωμένη" (wc-completed), με βάση τη σχετική ρύθμιση.

## [1.0.13] - 2026-08-10
### Διορθώθηκαν (Fixed)
- **Σημαντική διόρθωση ασφαλείας στο Webhook**: αν δεν είχε οριστεί Webhook Secret, το endpoint δεχόταν αιτήματα από οποιονδήποτε. Πλέον το αίτημα απορρίπτεται (401) όταν λείπει το secret, και η σύγκριση του token γίνεται με ασφαλή μέθοδο (`hash_equals`).
- Δημιουργείται αυτόματα ένα τυχαίο Webhook Secret κατά την ενεργοποίηση, ώστε το endpoint να μην μένει ποτέ απροστάτευτο.
- Το πεδίο Webhook Secret δεν μπορεί πλέον να αποθηκευτεί κενό κατά λάθος — διατηρείται η προηγούμενη τιμή και εμφανίζεται προειδοποίηση.

### Προστέθηκαν (Added)
- Εικονίδιο του plugin στη σελίδα ρυθμίσεων, όπως και στην Pro έκδοση.

## [1.0.1] - 2026-07-20
### Διορθώθηκαν (Fixed)
- Διορθώθηκε σφάλμα όπου η κατάσταση ακύρωσης από το Skroutz (status: `cancelled` με διπλό "l") δεν αναγνωριζόταν σωστά στο webhook, με αποτέλεσμα να μην ενημερώνεται η παραγγελία στο WooCommerce σε Ακυρωμένη.
- Προστέθηκε το σωστό εικονίδιο και χρώμα (Κόκκινο / dashicons-dismiss) για το Meta Box όταν η κατάσταση της παραγγελίας είναι `CANCELLED`.

## [1.0.0] - 2026-07-17
### Προστέθηκαν (Added)
- Ολοκληρωμένη υποστήριξη Διεθνοποίησης (Internationalization - i18n) σε όλα τα αρχεία του Plugin (Settings, Admin, Webhook, API, Sync, Logger).
- Νέο αρχείο `readme.txt` συμβατό με τις προδιαγραφές του WordPress.
- Το αρχείο `CHANGELOG.md` για καταγραφή των αλλαγών.
- Εξωτερικό αρχείο `admin.css` (assets/css/admin.css) για τα χρώματα των καταστάσεων (ώστε να φύγουν τα inline styles από τον κώδικα).

### Βελτιώθηκαν (Changed)
- Όλα τα hardcoded λεκτικά ("καρφωτά" μηνύματα σε ελληνικά/αγγλικά) αντικαταστάθηκαν από τις συναρτήσεις μετάφρασης του WordPress (`__()`, `esc_html_e()`, κλπ.) με text-domain `codihi-skroutz`.
- Καλύτερη ασφάλεια κατά την εμφάνιση δεδομένων (Data Escaping) σύμφωνα με τα standards του WordPress.
- Η кеφαλίδα του κεντρικού αρχείου (Plugin Header) ελέγχθηκε και επιβεβαιώθηκε με τον δημιουργό (Author: Codihi).
