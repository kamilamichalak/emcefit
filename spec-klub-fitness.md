# Specyfikacja: System zarządzania klubem fitness

Wersja: 0.1 (draft roboczy) | Data: 2026-09-01

---

## 1. Cel projektu

Aplikacja webowa do zarządzania klubem fitness: baza klientów, karnety i płatności,
rezerwacje zajęć grupowych, w przyszłości plany treningowe i obsługa wielu trenerów/lokalizacji.

Zasady biznesowe (np. zasady rezygnacji z zajęć, ważność karnetów, kary za spóźnienia)
mają zostać uzupełnione na podstawie regulaminu klubu — **do zrobienia w kroku 2**.

---

## 2. Role użytkowników

| Rola | Uprawnienia |
|---|---|
| **Admin** | pełny dostęp: klienci, płatności, grafik, ustawienia klubu |
| **Trener** | podgląd/edycja swojego grafiku, lista zapisanych na zajęcia, (w Fazie 3: plany treningowe) |
| **Klient** | swój profil, historia płatności/karnet, rezerwacja i odwołanie zajęć |

> Uwaga projektowa: mimo że na start jest 1 trener, tabela `trainers` i uprawnienia
> budujemy od razu jako relację 1-do-wielu (klub ↔ trenerzy), żeby dodanie kolejnego
> trenera było zmianą danych, a nie zmianą kodu.

---

## 3. Zakres funkcjonalny — fazy

### Faza 1 (MVP) — klienci i płatności
- CRUD klientów (dane osobowe, kontakt, status aktywny/nieaktywny)
- Rodzaje karnetów zgodne z cennikiem klubu, m.in.:
  - **Abonament zamknięty (z rezerwacją miejsc)** — zależny od częstotliwości zajęć w tygodniu (1x/2x/3x/4x) i długości okresu (miesięczny lub krótkoterminowy 2-3 tyg., jednorazowo, bez ciągłości)
  - **Abonament otwarty** — pakiet X wejść, ważny 5 tygodni od daty pierwszego wejścia, bez gwarancji stałego miejsca
  - **Abonament bez limitu** — miesięczny, nielimitowana liczba wejść na zasadzie dostępnych miejsc
  - **Wejście jednorazowe** oraz **dodatkowy trening przy aktywnym abonamencie** (dopłata)
- Każdy typ karnetu konfigurowalny przez admina: cena, liczba wejść (jeśli dotyczy), tryb liczenia ważności (miesiąc kalendarzowy / X tygodni od pierwszego wejścia), tryb rezerwacji (stały/otwarty)
- Rejestrowanie płatności — **ręcznie, na podstawie przelewów bankowych** (regulamin nie przewiduje płatności online → integracja ze Stripe niepotrzebna w MVP, mniej pracy na start)
- Dashboard admina: kończące się karnety, niezaksięgowane/zaległe wpłaty, licznik aktywnych abonamentów otwartych (regulamin: limit 20/mies.)

### Faza 2 — rezerwacje zajęć
- **Grupy zajęciowe** (stałe, powtarzalne terminy tygodniowe, np. "Pon/Śr 18:00") — klient z abonamentem zamkniętym zapisuje się do grupy na cały okres ważności karnetu
- Klient z abonamentem otwartym/bez limitu zapisuje się na pojedyncze wystąpienia zajęć, wyłącznie na wolne miejsca, bez gwarancji stałego miejsca
- **Kluczowa reguła:** rezerwacja jest potwierdzona dopiero po zaksięgowaniu wpłaty, a kolejność na liście/liście oczekujących wynika z **daty zaksięgowania płatności, nie daty zgłoszenia**
- Odwołanie pojedynczych zajęć (abonament zamknięty) → prawo do **odrobienia** w tym samym miesiącu kalendarzowym, na wolnych miejscach w innych grupach, przy zgłoszeniu min. 1h przed zajęciami
- **Cykl potwierdzania kontynuacji** — pod koniec miesiąca klient musi potwierdzić chęć kontynuacji na kolejny miesiąc; brak potwierdzenia/wpłaty do 28. dnia miesiąca = automatyczne zwolnienie miejsca
- Niewykorzystane wejścia nie przechodzą na kolejny miesiąc i nie podlegają zwrotowi

### Faza 3 (backlog, nie teraz)
- Panel trenera z planami treningowymi dla klientów
- Wielolokalizacyjność / multi-tenant
- Aplikacja mobilna / PWA
- Płatności cykliczne online (np. Stripe)
- Powiadomienia e-mail/SMS
- Edycja cennika/typów karnetów przez admina w panelu (w Fazie 1 to dane startowe/seed;
  edycja samej ceny wdrożona wcześniej — sekcja 14; pełny CRUD pozostałych atrybutów
  typu karnetu wciąż w backlogu)

---

## 4. Model danych (szkic)

```
clubs
 └─ id, nazwa, dane_kontaktowe

users              -- wspólna tabela logowania (admin/trener/klient)
 └─ id, imie, nazwisko, email, hash_hasla, rola, club_id

clients            -- rozszerzenie usera o dane specyficzne dla klienta
 └─ id, user_id, telefon, data_urodzenia,
    status (JEDEN status klienta: aktywny/nieaktywny; nowy klient = nieaktywny;
      ustawiany przez admina ręcznie ALBO automatycznie, gdy klient ukończy aktywację
      z linku — patrz sekcja 12), data_dolaczenia,
    regulamin_zaakceptowany_at, oswiadczenie_zdrowotne_at,
    zaproszenie_wykorzystane_at (nullable — czy klient skonfigurował LOGOWANIE przez link:
      puste = nie ma hasła, nie zaloguje się; wypełnione = może. To NIE jest osobny status
      w UI, tylko funkcja — aktywny klient nie musi mieć skonfigurowanego logowania)

trainers           -- rozszerzenie usera o dane trenera
 └─ id, user_id, specjalizacja

membership_types   -- rodzaje karnetów wg cennika klubu, konfigurowane przez admina
 └─ id, nazwa, tryb (zamkniety / otwarty / bez_limitu / jednorazowe),
    sesje_w_tygodniu (nullable), liczba_wejsc (nullable),
    okres_waznosci_typ (miesiac_kalendarzowy / tygodnie_od_pierwszego_wejscia),
    okres_waznosci_wartosc, cena

memberships        -- karnet przypisany klientowi
 └─ id, client_id, membership_type_id,
    cena_ustalona (decimal — migawka ceny z membership_types.cena W MOMENCIE założenia
    karnetu; nie zmienia się, nawet jeśli cennik zostanie później zedytowany, Prompt 11),
    zarejestrowane_przez_id (nullable, FK do users — NULL gdy klient zapisał się sam,
    wypełnione ID admina/trenera, gdy zrobił to w jego imieniu),
    zmodyfikowane_przez_id (nullable, FK do users — wypełniane, gdy admin ręcznie
    zmieni typ/cenę karnetu PO jego utworzeniu, np. rabat), zmodyfikowane_at (nullable),
    notatka_admina (nullable, text — np. "rabat świąteczny"),
    data_pierwszego_wejscia, data_od, data_do, wejscia_pozostale,
    kontynuacja_potwierdzona (bool, resetowane co miesiąc)

membership_class_groups  -- NOWOŚĆ: wybrane zajęcia w ramach karnetu zamkniętego (relacja wiele-do-wielu,
                          -- bo klient może wybrać kilka różnych zajęć/tydzień w ramach jednego karnetu)
 └─ id, membership_id, class_group_id

payments
 └─ id, client_id, membership_id, kwota, data_zgloszenia,
    data_zaksiegowania (nullable), status (oczekuje/zaksiegowana/anulowana), tytul_przelewu

class_types        -- np. Body Pump, TBC, TBC Max, HIIT, Fit Dance, Funkcjonal Choreo Step, Mix Treningowy
 └─ id, nazwa, opis, wymaga_sprzetu (np. "sztangi", nullable, informacyjnie),
    kolor (hex, np. #E91E63 — do wizualnego oznaczenia na grafiku),
    domyslny_limit_miejsc (liczba, domyślnie 20)

class_groups       -- wzorzec tygodniowy, wersjonowany per miesiąc
 └─ id, class_type_id, trainer_id, dzien_tygodnia (pon-pt), godzina,
    czas_trwania_min (domyślnie 55), limit_miejsc,
    obowiazuje_od (rok-miesiąc), obowiazuje_do (nullable, rok-miesiąc)

class_schedule     -- konkretne wystąpienie zajęć w danym dniu (generowane z class_groups na dany miesiąc)
 └─ id, class_group_id, data, godzina (może odbiegać od wzorca dla pojedynczego wystąpienia),
    status (planowane/odwolane), powod_odwolania (nullable)

zapisy_miesieczne  -- NOWOŚĆ: czy admin otworzył zapisy klientów na dany miesiąc
 └─ id, rok, miesiac, zapisy_otwarte (bool, domyślnie false), otwarte_od (nullable, timestamp)
    -- wygenerowanie harmonogramu (class_schedule) NIE otwiera zapisów automatycznie;
    -- to zawsze świadoma, osobna decyzja admina (patrz sekcja 13)

reservations
 └─ id, client_id, class_schedule_id, membership_id,
    status (oczekuje_platnosci/potwierdzona/waitlist/zwolnione/odrobiona),
    data_zgloszenia, data_potwierdzenia (= data zaksięgowania powiązanej płatności)

makeup_credits     -- odrobienia po odwołaniu zajęć (przez klienta LUB z góry przez admina)
 └─ id, client_id, source_reservation_id, wygasa_koniec_miesiaca (bool), wykorzystany (bool)
```

To jest szkic pod Fazę 1+2 — nie modelujemy jeszcze planów treningowych (Faza 3).

**Uwaga:** kolejność w `reservations`/waitliście ustalana jest po `data_potwierdzenia` (czyli po zaksięgowaniu wpłaty), a nie po `data_zgloszenia` — to bezpośrednio z regulaminu (pkt 36: "o miejscu na liście decyduje kolejność wpłat, nie zgłoszeń").

**Logika wzorca miesięcznego (`class_groups`):** admin ustawia wzorzec tygodniowy raz — obowiązuje przez cały miesiąc kalendarzowy i, dopóki nie zostanie świadomie zamknięty, **dziedziczony jest bezterminowo przez kolejne miesiące** (patrz niżej). Z zatwierdzonego wzorca generowane są konkretne wystąpienia w `class_schedule` dla wszystkich dni danego miesiąca. Admin może odwołać pojedyncze wystąpienie w `class_schedule` (np. z powodu święta) bez ruszania wzorca — to automatycznie tworzy `makeup_credits` dla klientów zapisanych na stałe w tej grupie.

**Dziedziczenie wzorca w widoku (read-only).** Wiersz `class_groups` z `obowiazuje_do = null` obowiązuje bezterminowo — czyli wzorzec ułożony na wrzesień "widać" też w październiku, listopadzie itd., dopóki nie zostanie zamknięty. Żeby nie wprowadzać w błąd (i nie dopuścić do przypadkowej edycji wielu miesięcy naraz), panel rozróżnia:
- **miesiąc własny** — ma co najmniej jeden wiersz `class_groups` z `obowiazuje_od` w tym miesiącu → pełna edycja (dodawanie / edycja / usuwanie zajęć)
- **miesiąc dziedziczony** — pokazuje wzorzec, ale żaden wiersz nie jest w nim zakotwiczony → widok tylko do odczytu, wyszarzony, z informacją "Wzorzec dziedziczony z: \<miesiąc\>" i przyciskiem "Skopiuj wzorzec na \<ten miesiąc\>"

Kopiowanie (`class_groups.copy`) przyjmuje miesiąc docelowy: zamyka wiersze dziedziczone (`obowiazuje_do` = miesiąc poprzedzający docelowy) i tworzy ich kopie z `obowiazuje_od` = miesiąc docelowy, `obowiazuje_do = null`. Działa tak samo dla "skopiuj bieżący na kolejny" i "uczyń ten (dziedziczony) miesiąc edytowalnym". Jeśli miesiąc docelowy ma już własny wzorzec — ostrzeżenie i nadpisanie tylko po wyraźnym potwierdzeniu.

---

## 5. Kluczowe przepływy (user flows)

1. **Admin dodaje klienta** → przypisuje karnet → odhacza płatność
2. **Admin/trener tworzy grafik zajęć** na dany tydzień
3. **Klient loguje się** → widzi grafik → rezerwuje miejsce (system sprawdza ważność karnetu/limit wejść)
4. **Klient odwołuje rezerwację** → zwolnione miejsce trafia do pierwszej osoby z waitlisty
5. **Admin widzi dashboard**: kończące się karnety, zaległości płatnicze, frekwencja na zajęciach

---

## 6. Stack technologiczny

- **Backend:** Laravel (PHP) — routing, logika biznesowa, autoryzacja
- **Frontend:** Vue 3 + Inertia.js (SPA-like, bez osobnego REST API)
- **Baza danych:** MySQL
- **Autoryzacja/role:** Laravel Breeze + `spatie/laravel-permission`
- **Płatności (Faza 2+):** Laravel Cashier (Stripe) — na start płatności ręczne/gotówkowe
- **Styling:** Tailwind CSS (domyślnie idzie z Breeze, dobrze się integruje z Vue)

## 7. Architektura pod dalszy rozwój

Żeby dało się to "mądrze rozwijać":
- **Podział na moduły/domeny** w kodzie (np. `app/Domain/Clients`, `app/Domain/Memberships`,
  `app/Domain/Reservations`) zamiast wszystkiego w jednym folderze kontrolerów — łatwiej o
  dodawanie nowych funkcji bez rozjeżdżania się kodu.
- **Migracje bazy danych od pierwszego dnia** (Laravel to wymusza) — pełna historia zmian schematu.
- **Seedery i fabryki testowe** — do szybkiego generowania danych testowych przy rozwoju z AI.
- **Testy** przynajmniej na kluczowej logice (np. "czy klient bez ważnego karnetu może się zapisać na zajęcia" — to musi być pokryte testem, bo to reguła biznesowa łatwa do przypadkowego zepsucia).
- **Konfigurowalność przez admina** zamiast hardkodowania (np. rodzaje karnetów, typy zajęć) — mniej zmian w kodzie przy zmianach biznesowych.

---

## 8. Zasady biznesowe z regulaminu — już uwzględnione w modelu

- Odwołanie zajęć (abonament zamknięty): zgłoszenie min. 1h przed, prawo do odrobienia w tym samym miesiącu, na wolnych miejscach w innych grupach
- Niewykorzystane wejścia **nie** przechodzą na kolejny miesiąc i **nie** podlegają zwrotowi
- Zamrażanie karnetu: **regulamin tego nie przewiduje** — nie implementujemy w MVP
- Okres próbny / pierwsze zajęcia gratis: **regulamin tego nie przewiduje**
- Płatności wyłącznie przelewem bankowym, rejestrowane ręcznie przez admina — brak integracji online w MVP
- Kolejność na liście/waitliście wg daty zaksięgowania wpłaty, nie zgłoszenia

## 8a. Decyzje podjęte

- Limit 20 abonamentów otwartych/mies. → **nieegzekwowany przez system**, tylko licznik informacyjny na dashboardzie admina (już w zakresie Fazy 1)
- Potwierdzanie kontynuacji → **klient sam potwierdza** przyciskiem w swoim panelu (wpływa na `memberships.kontynuacja_potwierdzona`)
- Cennik karnetów w Fazie 1 → **dane startowe (seed)** wpisane raz na podstawie obecnego cennika; edycja przez admina w panelu to zadanie na Fazę 3 (dopisane do backlogu)
- **Wzorzec grafiku: dziedziczenie zamiast automatycznej kopii** (dodane 2026-09-01) — wzorzec `class_groups` z otwartym `obowiazuje_do` obowiązuje do odwołania; przyszłe miesiące dziedziczą go w trybie read-only (wyszarzone), a nie dostają automatycznej kopii. Osobny wzorzec dla danego miesiąca powstaje dopiero po świadomym kliknięciu "Skopiuj wzorzec". Uzasadnienie: brak mylącego wrażenia "już skopiowane" i brak ryzyka, że edycja jednego miesiąca po cichu zmienia pozostałe.

**Założenie robocze** (do potwierdzenia, ale przyjmuję jako rozsądny domyślny wybór): przy pierwszej rejestracji/zakupie karnetu w systemie klient zaznacza checkbox "zapoznałem się z regulaminem" i "oświadczam brak przeciwwskazań zdrowotnych" — to prosty do wdrożenia ślad prawny (pola `regulamin_zaakceptowany_at`, `oswiadczenie_zdrowotne_at` już są w modelu `clients`). Daj znać, jeśli wolisz to zostawić poza systemem.

- **Bezpieczeństwo kont personelu** (dodane 2026-09-01) — Laravel Breeze domyślnie zawiera
  samoobsługową funkcję "Usuń konto" w ustawieniach profilu, dostępną dla każdego
  zalogowanego użytkownika. Dla ról **admin** i **trener** ta opcja jest zablokowana/ukryta
  — nikt nie może przypadkowo usunąć własnego konta administratora ani trenera. Usuwanie
  kont personelu (jeśli kiedyś będzie potrzebne) ma być świadomą, osobną funkcją z
  dodatkowymi zabezpieczeniami, a nie czymś dostępnym jednym kliknięciem w ustawieniach.
- **Blokady usuwania danych** (dodane 2026-12-23, po incydencie z regeneracją grudnia) —
  w bazie usuwanie karnetu, zajęć czy konta kasuje kaskadowo zapisy, odrobienia i wpłaty,
  więc w panelu nie da się usunąć niczego, co ma już zapisy klientek:
  regeneracja harmonogramu (przycisk znika, gdy w miesiącu są karnety lub zapisy), usunięcie
  zajęć z grafiku i nadpisanie wzorca (gdy są zapisy), usunięcie karnetu (tylko karnet bez
  żadnych zapisów i bez zaksięgowanej wpłaty — np. dodany przez pomyłkę), usunięcie typu zajęć
  (tylko gdy nie ma go w żadnym grafiku). Klientka nie usuwa konta sama (także na serwerze) —
  prośba idzie przez Pomoc.
  - 2026-12-29: **kopiowanie wzorca** na miesiąc, który ma już wygenerowany grafik, jest zablokowane
    (incydent 27.12 — kopia zamknęła grupy z terminami i zapisami, zapisy na styczeń stanęły).
  - 2026-12-30: **karnet dodany przez pomyłkę** studio usuwa samo, gdy nic z niego nie wykorzystano:
    klientka nie była na żadnych zajęciach z tego karnetu (minione zajęcia, z których nie zwolniła
    miejsca) i nie wykorzystała ani nie zamieniła na odliczenie odrobienia z niego. Razem z karnetem
    znikają jego zapisy, niewykorzystane odrobienia i wpłaty (okno potwierdzenia ostrzega o kwocie
    do zwrotu); odrobienia z innych karnetów użyte do odrabiania na nim wracają do klientki.

---

## 9. Jak pracować z Claude w VSC — zasada ogólna

1. Trzymaj plik `spec-klub-fitness.md` w głównym katalogu repozytorium.
2. Na początku **każdego** promptu poniżej wklej: *"Przeczytaj plik spec-klub-fitness.md w repo, to nasza specyfikacja projektu."* — dzięki temu Claude ma pełny kontekst biznesowy, a nie tylko to, co zdąży zapamiętać z czatu.
3. Rób jeden prompt = jeden, względnie mały krok. Po każdym: uruchom aplikację, sprawdź czy działa, dopiero potem przechodź dalej. Nie łącz kilku kroków w jeden wielki prompt — trudniej wtedy złapać błąd i cofnąć się do działającej wersji.
4. Po każdym kroku rób commit w git, zanim przejdziesz do następnego — to Twój "punkt zapisu", do którego zawsze możesz wrócić.

## 10. Gotowe prompty — Faza 1, krok po kroku

**Prompt 1 — inicjalizacja projektu**
```
Przeczytaj plik spec-klub-fitness.md w repo — to specyfikacja projektu, którą będziemy
implementować krok po kroku. Na razie tylko inicjalizacja, bez żadnej logiki biznesowej.

Załóż nowy projekt Laravel z:
- Laravel Breeze (starter kit z Inertia + Vue 3, nie Blade)
- Tailwind CSS (idzie domyślnie z Breeze)
- spatie/laravel-permission do ról (admin/trener/klient)
- bazą MySQL skonfigurowaną w .env (zostaw dane do uzupełnienia przeze mnie)

Po instalacji pokaż mi strukturę katalogów i wyjaśnij krótko gdzie będziemy dodawać
kolejne moduły (models/migrations/controllers) zgodnie z podziałem na domeny
opisanym w sekcji 7 specyfikacji.
```

**Prompt 2 — migracje i modele: klienci i karnety**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (Model danych) i sekcję 8/8a.

Stwórz migracje i modele Eloquent dla: clients, membership_types, memberships, payments
— dokładnie wg pól opisanych w sekcji 4. Dodaj odpowiednie relacje między modelami
(np. Client hasMany Membership, Membership belongsTo MembershipType).

Nie twórz jeszcze żadnych kontrolerów ani widoków — na tym etapie tylko baza danych
i modele. Na koniec pokaż mi diagram relacji w formie tekstowej, żebym mógł zweryfikować
przed dalszą pracą.
```

**Prompt 3 — dane startowe (seed) wg cennika klubu**
```
Przeczytaj spec-klub-fitness.md. W cenniku klubu (możesz go znaleźć w opisie
membership_types w sekcji 4 i decyzjach w sekcji 8a) mamy następujące typy karnetów:
[tu wklej treść cennika z Image 5 — ceny za 1x/2x/3x/4x w tygodniu, abonament otwarty,
abonament bez limitu, wejście jednorazowe, dodatkowy trening]

Stwórz seeder Laravel, który wypełni tabelę membership_types tymi danymi.
```

**Prompt 4 — panel admina: klienci**
```
Przeczytaj spec-klub-fitness.md. Zaimplementuj panel admina (rola: admin) do zarządzania
klientami: lista, dodawanie, edycja, zmiana statusu aktywny/nieaktywny.
Użyj Inertia + Vue 3, stylowanie Tailwind. Trzymaj się podziału na domeny z sekcji 7
(np. logika w app/Domain/Clients, kontroler cienki).

Nie rób jeszcze przypisywania karnetów — to osobny krok.
```

**Prompt 5 — panel admina: karnety i płatności**
```
Przeczytaj spec-klub-fitness.md, sekcję 8 (zasady biznesowe) i 8a (decyzje).

Dodaj do panelu admina: przypisywanie karnetu (membership) do klienta z listy
membership_types, oraz ręczne rejestrowanie/odhaczanie płatności (status:
oczekuje/zaksięgowana). Pamiętaj, że płatności to wyłącznie przelewy bankowe —
admin ręcznie oznacza wpłatę jako zaksięgowaną po sprawdzeniu wyciągu.

Dodaj też prosty dashboard: karnety kończące się w ciągu 7 dni, niezaksięgowane
płatności, licznik aktywnych abonamentów otwartych w tym miesiącu (informacyjnie,
limit 20 nie jest blokowany przez system — zgodnie z sekcją 8a).
```

Po tych 5 promptach masz działającą Fazę 1. Przetestuj ją realnie (dodaj kilku klientów, przypisz karnety, odhacz płatności) zanim przejdziemy do Fazy 2 — rezerwacji zajęć. To jest bardziej złożona logika (grupy, kolejka wg wpłat, odrabianie), więc lepiej rozbić ją na prompty dopiero po tym, jak zobaczysz Fazę 1 na żywo i ewentualnie coś doprecyzujemy.

## 11. Faza 2, krok 1 — harmonogram zajęć (grafik)

Zanim zajmiemy się rezerwacjami klientów, robimy najpierw narzędzie dla admina do układania grafiku —
zgodnie z wzorcem tygodniowym opisanym w sekcji 4 (`class_groups` → `class_schedule`).

**Prompt 6 — migracje: class_types, class_groups, class_schedule**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (Model danych), fragment o class_types/class_groups/
class_schedule i logice wzorca miesięcznego.

Stwórz migracje i modele Eloquent dla: class_types, class_groups, class_schedule — dokładnie
wg pól opisanych w sekcji 4. Dodaj relacje (ClassGroup belongsTo ClassType i Trainer,
ClassGroup hasMany ClassSchedule).

Stwórz też seeder dla class_types z przykładowymi typami zajęć: Body Pump, TBC, TBC Max,
HIIT, Fit Dance, Fit Dance Step, Funkcjonal Choreo Step, Mix Treningowy.

Nie twórz jeszcze kontrolerów ani widoków — tylko baza danych, modele i seeder.
```

**Prompt 6a — panel admina: zarządzanie typami zajęć**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (class_types).

Zaimplementuj w panelu admina prosty CRUD dla typów zajęć (class_types): lista, dodawanie,
edycja, usuwanie. Pola: nazwa, opis, wymaga_sprzetu (opcjonalne, informacyjnie np. "sztangi").

To ma być niezależne od układania grafiku — admin najpierw buduje sobie "słownik" typów
zajęć w tym miejscu, a dopiero w kolejnym kroku (Prompt 7) będzie z niego wybierał przy
układaniu wzorca tygodniowego. Nie dotykaj jeszcze class_groups/class_schedule.
```

**Prompt 6b — kolor i domyślny limit miejsc dla typu zajęć**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (class_types).

Dodaj do class_types dwa nowe pola (migracja + aktualizacja modelu):
- kolor (hex, np. #E91E63)
- domyslny_limit_miejsc (integer, domyślnie 20)

Rozszerz formularz dodawania/edycji typu zajęć (z Promptu 6a) o:
- wybór koloru przez colorpicker (input type="color" wystarczy na start, nie potrzeba
  zewnętrznej biblioteki)
- pole liczbowe na domyślny limit miejsc, wstępnie wypełnione wartością 20

Na liście typów zajęć w panelu pokaż mały kolorowy znacznik (kropka/pasek) obok nazwy,
żeby kolor był widoczny już na tym etapie — przyda się później przy budowaniu grafiku.

Nie dotykaj jeszcze class_groups/class_schedule — to wciąż tylko słownik typów zajęć.
```

**Prompt 7 — panel admina: edycja wzorca tygodniowego**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (logika wzorca miesięcznego) i sekcję 11.

Zaimplementuj w panelu admina widok tygodniowego wzorca zajęć (class_groups) w formie
tabeli/kalendarza: dni tygodnia jako kolumny (pon-pt), a w każdej kolumnie lista zajęć
z godziną, typem i limitem miejsc — podobnie jak w grafiku klubu (kilka zajęć dziennie,
różne godziny, jeden trener na start). Każde zajęcia oznacz kolorem przypisanym do ich
typu (class_types.kolor) — dla łatwej wizualnej orientacji w tygodniu.

Admin może: dodać nowe zajęcia do wzorca (dzień, godzina, typ zajęć, limit miejsc —
domyślnie podpowiadany z class_types.domyslny_limit_miejsc, ale edytowalny per konkretne
zajęcia, opcjonalnie zmiana czasu trwania z domyślnych 55 min), edytować istniejące, usunąć.

Na razie NIE implementuj jeszcze generowania class_schedule ani logiki "nowy miesiąc
kopiuje poprzedni" — to osobny krok. Skup się wyłącznie na CRUD wzorca.
```

**Prompt 8a — generowanie harmonogramu miesięcznego z wzorca + widok kalendarza**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (logika wzorca miesięcznego) i sekcję 11.

Zaimplementuj generowanie harmonogramu miesięcznego (class_schedule) na podstawie
aktualnego wzorca tygodniowego (class_groups) dla wskazanego miesiąca — czyli
"sklonowanie" każdego dnia tygodnia z wzorca na wszystkie pasujące daty w tym miesiącu
(np. każdy poniedziałek w danym miesiącu dostaje kopię zajęć z wzorca "Poniedziałek").

Dodaj w panelu admina przycisk "Wygeneruj harmonogram na [miesiąc]" oraz widok kalendarza
miesięcznego pokazujący wszystkie wygenerowane wystąpienia zajęć (z kolorami wg typu
zajęć, tak jak w widoku tygodniowym wzorca). Kliknięcie w dzień pokazuje listę zajęć
tego dnia.

Jeśli harmonogram dla danego miesiąca był już wygenerowany, ponowne kliknięcie przycisku
nie powinno tworzyć duplikatów — dodaj sensowne zabezpieczenie (np. ostrzeżenie, że
harmonogram już istnieje, z opcją regeneracji).

Nie implementuj jeszcze odwoływania pojedynczych zajęć — to osobny krok (Prompt 8b).
```

**Prompt 8b — odwoływanie pojedynczej instancji zajęć**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (class_schedule, makeup_credits).

Dodaj w widoku kalendarza miesięcznego (z Promptu 8a) możliwość odwołania pojedynczego
wystąpienia zajęć — np. HIIT w konkretnym dniu, np. 6 września. Kliknięcie "Odwołaj"
przy konkretnych zajęciach: ustawia status = odwolane w class_schedule, prosi o krótki
powód (powod_odwolania), i NIE rusza reszty wzorca ani innych wystąpień tego samego
typu zajęć w innych dniach.

Odwołane zajęcia pokaż w kalendarzu wizualnie inaczej (np. przekreślone/wyszarzone),
zamiast usuwać je z widoku.

Na razie NIE twórz jeszcze makeup_credits dla klientów — nie mamy jeszcze żadnych
rezerwacji klientów w systemie (to osobny, kolejny duży etap). Ten prompt dotyczy
wyłącznie strony admina/harmonogramu.
```

**Prompt 8c — dziedziczenie wzorca i kopiowanie na nowy miesiąc**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (logika wzorca miesięcznego, dziedziczenie
wzorca w widoku) i sekcję 8a (decyzja: dziedziczenie zamiast automatycznej kopii).

W widoku wzorca tygodniowego (z Promptu 7) rozróżnij dwa stany dla wybranego miesiąca:
- miesiąc własny (ma co najmniej jeden wiersz class_groups z obowiazuje_od w tym
  miesiącu) → pełna edycja, jak dotychczas
- miesiąc dziedziczony (pokazuje wzorzec z wcześniejszego miesiąca, ale żaden wiersz
  nie jest w nim zakotwiczony) → widok tylko do odczytu, wyszarzony, z informacją
  "Wzorzec dziedziczony z: <miesiąc>" i przyciskiem "Skopiuj wzorzec na <ten miesiąc>"

Zaimplementuj kopiowanie (class_groups.copy) przyjmujące miesiąc docelowy: zamyka
wiersze dziedziczone (obowiazuje_do = miesiąc poprzedzający docelowy) i tworzy ich
kopie z obowiazuje_od = miesiąc docelowy, obowiazuje_do = null. Ten sam mechanizm
obsługuje zarówno "skopiuj bieżący na kolejny", jak i "uczyń ten dziedziczony miesiąc
edytowalnym" — z poziomu dowolnego dziedziczonego miesiąca w widoku.

Jeśli miesiąc docelowy ma już własny wzorzec — pokaż ostrzeżenie i nadpisz tylko po
wyraźnym potwierdzeniu.

Przy okazji: popraw nagłówek miesiąca w widoku wzorca — obecnie pokazuje np. "0000 2026"
zamiast czytelnej nazwy miesiąca po polsku (np. "Wrzesień 2026").

Nie zmieniaj logiki generowania class_schedule (Prompt 8a) — to osobny krok, wykonywany
dopiero po zatwierdzeniu/edycji skopiowanego wzorca na nowy miesiąc.
```

## 12. Faza 2, krok 2 — konta klientów i aktywacja dostępu

**Aktywacja klienta — jeden status, dwie ścieżki (MVP, bez automatycznych maili):**

`clients.status` to **jedyny status klienta** (aktywny / nieaktywny). Nowy klient = nieaktywny.
Osobno (nie jako drugi status w UI) istnieje fakt: czy klient ma **skonfigurowane logowanie**
(pole `zaproszenie_wykorzystane_at`) — czyli czy ustawił hasło i może się zalogować. Aktywny
klient **nie musi** mieć skonfigurowanego logowania.

**Ścieżka A — aktywacja ręczna przez admina**
- Na karcie klienta (lub liście) admin klika **„Aktywuj"** → `status = aktywny`. **Nic więcej:**
  bez hasła, bez zgód, bez konfiguracji logowania. Klient jest aktywnym członkiem, ale
  (dopóki nie przejdzie ścieżki B) **nie może się zalogować**.
- Admin w każdej chwili może **„Dezaktywować"** (`status = nieaktywny`) i ponownie „Aktywować".

**Ścieżka B — aktywacja przez klienta z linku**
1. Admin dodaje klienta (formularz: wyłącznie dane podstawowe — imię, nazwisko, email,
   telefon, data urodzenia; **bez** hasła i **bez** checkboxów regulaminu/oświadczenia).
   Nowy klient = nieaktywny. Po zapisie admin trafia od razu na **kartę klienta**.
2. Na karcie klienta admin klika **„Wygeneruj link aktywacyjny"** — system tworzy
   **podpisywany link (Laravel signed URL)**, ważny 7 dni, do publicznej strony aktywacji.
3. Admin **kopiuje link** i wysyła klientowi poza systemem (WhatsApp/Messenger) —
   bez maili automatycznych (to Faza 3).
4. Klient otwiera link i widzi: pełną treść regulaminu (przewijana), checkbox akceptacji
   regulaminu (wymagany), checkbox oświadczenia zdrowotnego (wymagany, pkt 5 regulaminu),
   formularz hasła z potwierdzeniem.
5. Po zatwierdzeniu: hasło zapisane, `regulamin_zaakceptowany_at` + `oswiadczenie_zdrowotne_at`
   + `zaproszenie_wykorzystane_at` wypełnione bieżącą datą, **`status = aktywny`** (klient sam
   się aktywował). Link jednorazowy — od tej pory nieaktywny.
6. Klient zostaje zalogowany i trafia do swojego panelu (na razie pusty/podstawowy).

**Ścieżka C — samodzielne założenie konta przez nową klientkę** (dodane 2026-12-23, przed styczniowym
naborem; zastępuje formularz /dane z XI–XII)
1. Publiczna strona **/dolacz** („Dołącz do Studia eMCeFit”; link na stronie głównej, przy logowaniu
   i w przewodniku): imię i nazwisko (dwa słowa), e-mail, telefon (nieobowiązkowo), zgoda RODO,
   ukryte pole-pułapka na boty, limit 10 zgłoszeń/min z jednego adresu.
2. System sam zakłada konto (nieaktywne, rola client, telefon w kartotece) i od razu wysyła
   zaproszenie z linkiem aktywacyjnym — dalej jak w ścieżce B (pkt 4–6), potem zapis i wpłata.
3. Bez zakładania konta: adres już w systemie → strona odsyła do logowania; imię i nazwisko
   klientki z listy studia bez maila albo bardzo podobne nazwisko u takiej klientki → zgłoszenie
   czeka na decyzję studia (ochrona przed przejęciem/zdublowaniem konta); ponad 40 nowych kont
   dziennie → też do decyzji. Każde zaproszenie to 1 mail z dziennego limitu wysyłki.
4. Stary link /dane prowadzi na stronę główną, /register na /dolacz; Breeze'owa rejestracja (konto bez
   kartoteki klientki) usunięta.

Link aktywacyjny działa, dopóki `zaproszenie_wykorzystane_at` jest puste — **niezależnie od
statusu**. Czyli po ścieżce A (ręcznej) link nadal można wysłać, żeby klient dokonfigurował
sobie logowanie.

**Prompt 9 — link aktywacyjny i aktywacja konta klienta**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (pole zaproszenie_wykorzystane_at) i sekcję 12
(pełny opis flow aktywacji konta klienta).

Treść regulaminu do wyświetlenia na stronie aktywacji:
[REGULAMIN ZAJĘĆ FITNESS — wersja obowiązująca, o charakterze wiążącym]

1. Postanowienia ogólne
1. Regulamin określa zasady uczestnictwa w zajęciach fitness organizowanych przez Studio Fitness eMCeFit.
2. Uczestnikiem zajęć może być wyłącznie osoba, która zapoznała się z niniejszym regulaminem i zaakceptowała jego treść.
3. Akceptacja regulaminu następuje poprzez zapisanie się na zajęcia, wykupienie wejścia jednorazowego lub abonamentu.

2. Warunki uczestnictwa
4. Udział w zajęciach możliwy jest po wykupieniu wejścia jednorazowego lub abonamentu zgodnie z obowiązującym cennikiem.
5. Uczestnik oświadcza, że nie posiada przeciwwskazań zdrowotnych do udziału w zajęciach oraz bierze w nich udział na własną odpowiedzialność.
6. Studio Fitness eMCeFit ani instruktorka nie ponoszą odpowiedzialności za urazy, kontuzje ani pogorszenie stanu zdrowia uczestnika powstałe w trakcie zajęć.
7. Jedne zajęcia fitness trwają 55 minut.
8. Podczas zajęć obowiązuje sportowe, zmienne obuwie z czystą podeszwą. Brak odpowiedniego obuwia może skutkować odmową udziału bez prawa do zwrotu opłaty.

3. Abonamenty i rezerwacje
9. Abonament miesięczny z rezerwacją miejsc dotyczy konkretnych, stałych terminów zajęć.
10. Abonament obowiązuje od pierwszego do ostatniego dnia opłaconego miesiąca kalendarzowego i gwarantuje rezerwację miejsca w wybranej grupie.
11. Opłata za abonament obejmuje 4 pełne tygodnie treningowe.
12. W przypadku miesięcy dłuższych niż 4 tygodnie, dodatkowe zajęcia realizowane są bezpłatnie i nie stanowią podstawy do zwiększenia opłaty.
13. W przypadku odwołania pojedynczych zajęć (przy zachowaniu 4 tygodni), opłata pozostaje bez zmian.
13a. Abonamenty krótkoterminowe (np. 2- lub 3-tygodniowe, z rezerwacją miejsca) nie podlegają ciągłości i nie stanowią opcji do stałej kontynuacji z miesiąca na miesiąc. Są to pakiety jednorazowe, przeznaczone np. na okres urlopu lub krótszej dostępności.
14. Niewykorzystane wejścia nie przechodzą na kolejny miesiąc.
15. Nieobecności mogą zostać odrobione wyłącznie w bieżącym miesiącu kalendarzowym, po wcześniejszym zgłoszeniu i tylko na wolnych miejscach w innych grupach.
16. Zwolnienie miejsca należy zgłosić najpóźniej 1 godzinę przed rozpoczęciem zajęć. Brak zgłoszenia skutkuje utratą prawa do odrobienia treningu.
17. Niewykorzystanie wszystkich wejść w abonamencie nie stanowi podstawy do zwrotu środków ani obniżenia kolejnej opłaty.

4. Abonament otwarty
18. Studio Fitness eMCeFit oferuje ograniczoną liczbę abonamentów otwartych – maksymalnie 20 miesięcznie.

Wariant 1 – na ilość wejść:
19. Abonament otwarty obowiązuje przez 5 tygodni od daty pierwszego wejścia.
20. Rozpoczęcie zajęć powinno nastąpić w ciągu 5 dni od daty zakupu.
21. W przypadku braku rozpoczęcia zajęć w tym terminie abonament aktywuje się automatycznie.
22. Abonament nie gwarantuje stałego miejsca w grupie.
23. Uczestnik zapisuje się wyłącznie na wolne miejsca.

Wariant 2 – nielimitowany:
24. Abonament nielimitowany obowiązuje od pierwszego do ostatniego dnia miesiąca kalendarzowego.
25. Uprawnia do nielimitowanego udziału w zajęciach (na zasadzie dostępnych miejsc).
26. Abonament nielimitowany sprzedawany jest wyłącznie na pełny miesiąc kalendarzowy.
27. W przypadku zakupu abonamentu w trakcie miesiąca, obowiązuje pełna opłata zgodnie z cennikiem.
28. Nie ma możliwości przesuwania okresu obowiązywania abonamentu na kolejny miesiąc.

5. Płatności i rezerwacje
29. Opłaty za zajęcia należy dokonywać przelewem na rachunek bankowy: 25 1140 2004 0000 3202 8400 1750
30. Tytuł przelewu: zajęcia fitness, imię i nazwisko + miesiąc, którego dotyczy płatność.

Zasady rezerwacji i płatności:
31. Zgłoszenie chęci udziału w zajęciach oznacza rezerwację miejsca i zobowiązuje do dokonania opłaty.
32. Opłata powinna zostać dokonana w dniu zgłoszenia.
33. Opłata za abonament otwarty musi zostać dokonana niezwłocznie po jego zgłoszeniu.
34. Brak wpłaty skutkuje anulowaniem rezerwacji i możliwością przyznania miejsca innej osobie.
35. Brak opłaty = brak rezerwacji miejsca, niezależnie od wcześniejszego zgłoszenia.
36. O miejscu na liście decyduje kolejność wpłat, nie zgłoszeń.
37. Dopiero po zaksięgowaniu wpłaty uczestnik zostaje wpisany na listę.
38. Abonamenty miesięczne należy opłacić do 28 dnia miesiąca poprzedzającego kolejny miesiąc treningowy.
39. W przypadku braku wpłaty lub potwierdzenia kontynuacji, miejsce zostaje zwolnione.

Weryfikacja listy:
40. Pod koniec każdego miesiąca przeprowadzana jest weryfikacja listy uczestników.
41. Uczestnik zobowiązany jest potwierdzić chęć kontynuacji zajęć.
42. Brak potwierdzenia traktowany jest jako rezygnacja i skutkuje zwolnieniem miejsca.

Zapisz tę treść jako osobny plik/zasób (np. resources/content/regulamin.md albo rekord w bazie
z możliwością edycji przez admina w przyszłości — na razie wystarczy statyczny plik), żeby nie
duplikować jej w kodzie widoku. Strona aktywacji ma go wyświetlać w czytelnej, przewijanej
formie z zachowanym podziałem na sekcje i punkty.

Zaimplementuj:
1. Zmodyfikuj formularz dodawania klienta (z Promptu 4): usuń z niego pole hasła oraz
   wszelkie checkboxy dotyczące regulaminu/oświadczenia zdrowotnego, jeśli istnieją —
   formularz admina ma zawierać wyłącznie dane podstawowe (imię, nazwisko, email,
   telefon, data urodzenia). Nowo utworzony klient dostaje status "nieaktywny" domyślnie.
   Po zapisaniu przekieruj admina na stronę karty klienta (szczegóły tego jednego
   klienta), a NIE na listę klientów.
2. Na stronie karty klienta dodaj przycisk "Wygeneruj link aktywacyjny", który tworzy
   podpisywany link (Laravel signed URL, ważny 7 dni) do publicznej strony aktywacji
   tego konkretnego klienta, i pokazuje go do skopiowania (np. w modalu z przyciskiem
   "Kopiuj").
3. Publiczną stronę aktywacji (dostępną tylko przez poprawny, ważny, niewykorzystany
   podpisany link) z: pełną treścią regulaminu (przewijana sekcja), checkboxem akceptacji
   regulaminu, checkboxem oświadczenia zdrowotnego (oba wymagane do przesłania formularza),
   formularzem ustawienia hasła z potwierdzeniem.
4. Po poprawnym przesłaniu: zapisz regulamin_zaakceptowany_at, oswiadczenie_zdrowotne_at,
   zaproszenie_wykorzystane_at (bieżąca data), ustaw hasło, zaloguj klienta automatycznie
   i przekieruj do jego panelu. Nie ruszaj clients.status — to osobne pole (status
   członkostwa), niezwiązane z dostępem do konta.
5. Link, który wygasł, został już wykorzystany, lub ma nieprawidłowy podpis — pokaż
   czytelny komunikat błędu zamiast łamać stronę.
6. Stwórz podstawowy, pusty na razie dashboard klienta (rola: klient) — wystarczy nagłówek
   powitalny, pełną zawartość dodamy w kolejnych promptach.

Jeśli strona karty klienta jeszcze nie istnieje jako osobny widok (dotąd mogliśmy operować
tylko na liście klientów) — stwórz ją. To dobre miejsce, żeby w przyszłości dodawać kolejne
sekcje (przypisane karnety, historia płatności) na jednym ekranie dot. konkretnego klienta.
```

**Prompt 9a — poprawki: polskie komunikaty błędów + rozdzielenie statusu członkostwa od dostępu do konta**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (pole zaproszenie_wykorzystane_at — uwaga o
rozróżnieniu od clients.status) i sekcję 12.

1. Skonfiguruj polskie tłumaczenia komunikatów walidacji Laravel — komunikaty typu
   "The email has already been taken." mają się wyświetlać po polsku (np. "Ten adres
   e-mail jest już zajęty.") w całej aplikacji, nie tylko na jednej stronie. Użyj
   standardowego mechanizmu lokalizacji Laravela (pliki lang/pl, APP_LOCALE=pl w .env).

2. Popraw pomyłkę z Promptu 9: obecnie proces aktywacji konta zmienia clients.status
   na "aktywny", co miesza dwa różne pojęcia. Rozdziel je:
   - clients.status (aktywny/nieaktywny) = status członkostwa klienta w klubie,
     ustawiany ręcznie przez admina, NIE ma nic wspólnego z logowaniem
   - dostęp do konta = wyznaczany WYŁĄCZNIE przez to, czy zaproszenie_wykorzystane_at
     jest wypełnione (aktywacja zrobiona) czy puste (czeka na aktywację)

   Cofnij zmianę clients.status w kontrolerze obsługującym aktywację — to pole ma
   zostać nietknięte w tym procesie.

3. Na karcie klienta popraw etykiety, żeby jasno rozróżniały oba pojęcia — np.
   "Status członkostwa: aktywny/nieaktywny" (z clients.status) osobno od
   "Dostęp do konta: aktywne/oczekuje na aktywację" (z zaproszenie_wykorzystane_at).
   Ta sama zasada na liście klientów, jeśli tam też coś się wyświetla.
```

**Prompt 9b — uproszczenie: jeden status + aktywacja ręczna nie konfiguruje logowania**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (clients.status, zaproszenie_wykorzystane_at)
i sekcję 12 ("Aktywacja klienta — jeden status, dwie ścieżki").

Wycofaj rozdzielenie z Promptu 9a na dwa równorzędne statusy. Zostaje JEDEN status
(clients.status: aktywny/nieaktywny). Konfiguracja logowania (zaproszenie_wykorzystane_at)
to nie drugi status w UI, tylko funkcja/informacja na karcie klienta.

1. Aktywacja ręczna przez admina = TYLKO przełączenie clients.status na "aktywny"
   (przycisk "Aktywuj" na karcie i na liście). Bez ustawiania hasła, bez zgód, bez
   konfiguracji logowania. "Aktywny" nie znaczy "może się zalogować". Odwrotnie:
   "Dezaktywuj" ustawia "nieaktywny".

2. Ścieżka z linkiem (Prompt 9) zostaje, ale po ukończeniu przez klienta USTAWIA
   clients.status = "aktywny" (klient sam się aktywował) — oprócz hasła, zgód i
   zaproszenie_wykorzystane_at. To jedyne miejsce poza ręcznym przełącznikiem, które
   rusza status.

3. Link aktywacyjny działa, dopóki zaproszenie_wykorzystane_at jest puste — niezależnie
   od statusu. Po ścieżce ręcznej (1) przycisk "Wygeneruj link aktywacyjny" nadal
   dostępny, żeby klient dokonfigurował sobie logowanie.

4. UI:
   - Lista klientów: jedna kolumna "Status" (Aktywny/Nieaktywny), akcja "Aktywuj"/
     "Dezaktywuj". Usuń kolumnę/badge "Konto" dodane w 9a.
   - Karta klienta: jeden chip statusu (Aktywny/Nieaktywny) + przycisk "Aktywuj"/
     "Dezaktywuj". Osobno, jako informacja (nie status), sekcja "Logowanie klienta":
     "skonfigurowane (od <data>)" albo "nie skonfigurowane" + przycisk
     "Wygeneruj link aktywacyjny" (widoczny, dopóki logowanie nie skonfigurowane).

Polskie komunikaty walidacji z Promptu 9a zostają bez zmian.
```

**Prompt 9c — zablokowanie usuwania kont admina i trenera**
```
Przeczytaj spec-klub-fitness.md, sekcję 8a (bezpieczeństwo kont personelu).

Domyślny starter kit Laravel Breeze zawiera samoobsługową funkcję "Usuń konto" w
ustawieniach profilu, dostępną dla każdego zalogowanego użytkownika. Zablokuj tę opcję
dla ról admin i trener — formularz/przycisk usuwania konta ma być niewidoczny (albo
wyraźnie zablokowany z komunikatem wyjaśniającym) dla tych dwóch ról. Dla roli klient
funkcjonalność może zostać bez zmian, o ile w ogóle mają dostęp do tego ekranu.

Sprawdź też, czy nie ma żadnej innej ścieżki w aplikacji, którą admin lub trener mógłby
usunąć własne (albo cudze) konto z rolą admin/trener — jeśli tak, zablokuj również ją.
Na tym etapie żadne konto z rolą admin/trener nie powinno dać się usunąć z poziomu UI.
Jeśli w przyszłości pojawi się taka potrzeba, zrobimy to świadomie jako osobną funkcję
z dodatkowymi zabezpieczeniami (np. wymóg potwierdzenia przez innego admina).
```

## 13. Faza 2, krok 3 — zapisy klientów na zajęcia (abonament zamknięty)

**Decyzje dot. tego etapu:**
- Cena karnetu zależy wyłącznie od **liczby wybranych zajęć/tydzień** (dystynktywnych
  `class_groups`), wg cennika (`membership_types`, tryb=zamkniety, sesje_w_tygodniu=N,
  okres_waznosci_typ=miesiac_kalendarzowy) — **niezależnie** od tego, czy klient planuje
  nieobecność w danym tygodniu, czy trener odwołał zajęcia z góry. Cena raz ustalona na
  start miesiąca się nie zmienia.
- **Doprecyzowanie (dodane 2026-09-01):** powyższe dotyczy sytuacji, gdy w danym tygodniu
  klient ma zaplanowaną nieobecność na CZĘŚCI swoich zajęć (np. odpuszcza środę, ale idzie
  na piątek) — tu cena rzeczywiście się nie zmienia, tylko powstaje makeup_credit. Inaczej
  jest, gdy klient planuje pominąć **cały tydzień** (żadnych swoich zajęć w tym tygodniu)
  — wtedy system ma automatycznie dopasować krótszy wariant karnetu z cennika (np. "3x w
  tygodniu — 2 tygodnie" zamiast miesięcznego), jeśli taki wariant istnieje. Szczegóły w
  Prompcie 10e.
- Rekompensata za nieobecność (własną, zaplanowaną z góry, LUB odwołanie przez
  trenera/admina) jest **taka sama**: klient dostaje `makeup_credit`. Na tym etapie MVP
  jest to **tylko licznik** ("masz X zajęć do odrobienia") na dashboardzie klienta —
  samoobsługowe zapisywanie się na odrobienie to zadanie na później (osobny prompt,
  po tym jak ten etap zadziała).
- Klient planuje nieobecność **per pojedyncze zajęcia** (konkretna data), nie "cały
  tydzień naraz" — bo tak działa już istniejący model `makeup_credits`
  (`source_reservation_id` wskazuje na jedną, konkretną rezerwację/wystąpienie).
  W praktyce: jeśli klient ma dwa różne zajęcia w tygodniu, może zaznaczyć nieobecność
  na jednym z nich, a iść na drugie — wybiera osobno dla każdej daty każdych zajęć.

**Uproszczenie na start:** klient wybiera zajęcia i płatność dotyczy **całego bieżącego/
nadchodzącego miesiąca kalendarzowego** (najczęstszy, "domyślny" wariant z cennika).
Zapisy na abonamenty krótkoterminowe (2-3 tyg., pakiety jednorazowe wg pkt 13a
regulaminu) i na abonament otwarty/bez limitu robimy w kolejnych, osobnych promptach —
nie mieszamy ich teraz, żeby nie komplikować pierwszego podejścia do zapisów.

**Prompt 10 — model danych: membership_class_groups**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (membership_class_groups) i sekcję 13.

Stwórz migrację i model Eloquent dla membership_class_groups (tabela pośrednicząca
między memberships i class_groups — relacja wiele-do-wielu). Jeśli w bazie istnieje
jeszcze stare pole memberships.class_group_id z wcześniejszej wersji modelu — usuń je
migracją i zastąp relacją przez membership_class_groups. Zaktualizuj model Membership
o relację belongsToMany(ClassGroup) przez tę tabelę pośredniczącą.

Nie twórz jeszcze żadnych kontrolerów ani widoków — tylko baza danych i modele.
```

**Prompt 10a — wybór zajęć na miesiąc z kalkulacją ceny na żywo**
```
Przeczytaj spec-klub-fitness.md, sekcję 13 (decyzje dot. zapisów klientów) i sekcję 4
(membership_types, class_groups, membership_class_groups).

Zaimplementuj w panelu klienta stronę "Zapisz się na zajęcia" dla nadchodzącego/bieżącego
miesiąca kalendarzowego:
- Lista dostępnych zajęć cyklicznych (class_groups) w tym miesiącu, pogrupowana wg dni
  tygodnia — dzień, godzina, typ zajęć (z kolorem), liczba wolnych miejsc
- Klient może zaznaczyć dowolną liczbę zajęć (checkboxy), które chce mieć w swoim
  cotygodniowym planie
- Na bieżąco (bez przeładowania strony) licz i pokazuj cenę: liczba zaznaczonych zajęć =
  sesje_w_tygodniu → dopasuj membership_type (tryb=zamkniety, sesje_w_tygodniu=liczba,
  okres_waznosci_typ=miesiac_kalendarzowy) i pokaż jego cenę
- Jeśli liczba zaznaczonych zajęć nie odpowiada żadnemu dostępnemu wariantowi cennika
  (np. więcej niż najwyższy dostępny wariant), pokaż czytelny komunikat zamiast błędu

Nie implementuj jeszcze: oznaczania planowanych nieobecności, przycisku "Zgłoś chęć
udziału"/zapisu do bazy, ani obsługi abonamentu otwartego/krótkoterminowego — to kolejne
kroki.
```

**Prompt 10b — planowane nieobecności i zgłoszenie zapisu**
```
Przeczytaj spec-klub-fitness.md, sekcję 13 (decyzje: rekompensata przez makeup_credit,
cena bez zmian) i sekcję 4 (reservations, makeup_credits).

Rozbuduj stronę z Promptu 10a:
1. Po zaznaczeniu zajęć (class_groups), pokaż pod każdymi z nich listę konkretnych dat
   tego miesiąca (wygenerowanych wcześniej wystąpień z class_schedule). Domyślnie
   wszystkie zaznaczone jako "będę". Klient może odznaczyć pojedynczą datę = "nie będę
   obecny/a" (planowana nieobecność).
2. Daty, które są już odwołane przez klub (class_schedule.status = odwolane), pokaż
   jako informacyjne, wyszarzone "odwołane przez klub" — nie do odznaczenia (są już
   wyłączone).
3. Dodaj przycisk "Zgłoś chęć udziału". Po kliknięciu:
   - utwórz membership (client_id, membership_type_id dopasowany jak w Prompcie 10a,
     data_od/data_do = cały miesiąc kalendarzowy)
   - utwórz wpisy membership_class_groups dla każdego wybranego class_group
   - dla każdej daty oznaczonej jako "będę": utwórz reservation ze statusem
     oczekuje_platnosci
   - dla każdej daty oznaczonej jako "nie będę" ORAZ każdej już odwołanej przez klub:
     utwórz reservation ze statusem odwolana i od razu makeup_credit (wygasa_koniec_miesiaca
     = true, wykorzystany = false)
   - NIE zmieniaj tu jeszcze niczego związanego z płatnością — admin nadal ręcznie
     zaksięgowuje wpłatę (Faza 1, Prompt 5), co potwierdza rezerwacje (już opisane
     w sekcji 4)
4. Po zgłoszeniu przekieruj klienta na stronę potwierdzenia z podsumowaniem: wybrane
   zajęcia, cena, dane do przelewu (numer konta, tytuł — z regulaminu, sekcja 5 pkt 29-30).
```

**Prompt 10c — licznik zajęć do odrobienia na dashboardzie klienta**
```
Przeczytaj spec-klub-fitness.md, sekcję 13.

Dodaj na dashboardzie klienta (z Promptu 9) prosty licznik: "Masz X zajęć do odrobienia"
— suma makeup_credits danego klienta gdzie wykorzystany = false i (wygasa_koniec_miesiaca
= false LUB jeszcze nie minął koniec bieżącego miesiąca). Na razie tylko informacyjnie,
bez możliwości samodzielnego zapisania się na odrobienie — to osobny, kolejny krok.
```

**Prompt 10d — admin ręcznie otwiera zapisy na dany miesiąc**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (zapisy_miesieczne) i sekcję 13.

Stwórz migrację i model dla nowej tabeli zapisy_miesieczne (rok, miesiac, zapisy_otwarte
domyślnie false, otwarte_od nullable). W panelu admina, na widoku harmonogramu miesięcznego
(z Promptu 8a), dodaj przełącznik "Zapisy otwarte" dla wybranego miesiąca — kliknięcie
tworzy/aktualizuje odpowiedni wiersz w zapisy_miesieczne i ustawia zapisy_otwarte=true
oraz otwarte_od=teraz, z możliwością ponownego zamknięcia.

WAŻNE: generowanie harmonogramu (Prompt 8a) NIE ma otwierać automatycznie zapisów —
to zawsze świadoma, osobna decyzja admina, oddzielna od samego układania grafiku.

Na stronie klienta "Zapisz się na zajęcia" (Prompt 10a/10b) sprawdź flagę zapisy_otwarte
dla wybranego miesiąca PRZED pokazaniem formularza wyboru zajęć. Jeśli zapisy nie są
otwarte, pokaż czytelny komunikat (np. "Zapisy na [miesiąc] nie zostały jeszcze otwarte
przez klub — sprawdź później.") zamiast formularza.
```

**Prompt 10e — automatyczne dopasowanie krótszego wariantu karnetu przy pominiętych całych tygodniach**
```
Przeczytaj spec-klub-fitness.md, sekcję 13 (doprecyzowanie: cały pominięty tydzień vs
pojedyncza nieobecność) i sekcję 4 (membership_types).

Rozbuduj kalkulację ceny na żywo (Prompt 10a) oraz logikę zgłoszenia (Prompt 10b) o
automatyczne dopasowanie krótszego wariantu karnetu, gdy klient planuje pominąć CAŁE
tygodnie (wszystkie swoje wybrane zajęcia w danym tygodniu zaznaczone jako "nie będę"):

1. Dla wybranego miesiąca i zestawu zaznaczonych zajęć, policz "tygodnie z obecnością"
   — tygodnie, w których klient ma zaznaczone przynajmniej jedno "będę" wśród swoich
   wybranych zajęć. Tygodnie, w których WSZYSTKIE wystąpienia zostały już odwołane przez
   klub (nie z wyboru klienta), pomiń całkowicie z tego liczenia (nie liczą się ani na
   plus, ani na minus).
2. Jeśli liczba tygodni z obecnością równa się liczbie wszystkich tygodni zajęć w tym
   miesiącu — użyj wariantu miesięcznego (jak dotychczas, bez zmian).
3. Jeśli jest mniejsza — spróbuj znaleźć membership_type z tryb=zamkniety,
   sesje_w_tygodniu = liczba wybranych zajęć/tydzień, okres_waznosci_typ =
   tygodnie_od_pierwszego_wejscia, okres_waznosci_wartosc = liczba tygodni z obecnością.
   Jeśli taki wariant istnieje w bazie (widzieliśmy w panelu, że są zaseedowane np.
   "3x/tydzień — 2 tygodnie", "3x/tydzień — 3 tygodnie" itd.) — zastosuj go. Liczba
   tygodni z obecnością NIE musi być tygodniami "z rzędu" — klient może pominąć
   dowolny, niekoniecznie ostatni czy pierwszy tydzień, liczy się tylko suma.
   USTAW: data_pierwszego_wejscia = data pierwszego "będę" w miesiącu, data_do = data
   ostatniego "będę" w tym miesiącu (NIE "pierwsze wejście + N tygodni" — to by błędnie
   zawężało zakres przy nie-kolejnych tygodniach, np. gdy klient ma zajęcia w tygodniu 1
   i 4, ale pomija 2-3).
4. Jeśli nie ma dopasowanego wariantu (np. przy 1 zajęciu/tydzień nie ma krótszych
   pakietów w cenniku, albo liczba tygodni z obecnością nie ma odpowiednika) — zastosuj
   wariant miesięczny jako bezpieczny fallback i pokaż klientowi czytelną informację:
   "Wybrany wzorzec obecności nie pasuje do żadnego krótszego pakietu — zastosowano cenę
   pełnego miesiąca."
5. Pokazuj cenę na żywo w trakcie zaznaczania (jak w Prompcie 10a), z krótkim opisem
   dopasowanego wariantu (np. "3x w tygodniu — 2 tygodnie: 130 zł" zamiast samej kwoty).

Pamiętaj: to dotyczy WYŁĄCZNIE całych pominiętych tygodni. Pojedyncza pominięta data w
tygodniu, w którym klient i tak ma inne zajęcia, nadal działa jak dotychczas (bez zmiany
ceny, tworzy makeup_credit) — nie miesza się z tą logiką.
```

**Prompt 10f — wizualne wyróżnienie liczby zajęć do odrobienia na ekranie zapisów**
```
Przeczytaj spec-klub-fitness.md, sekcję 13 (makeup_credits, dopasowanie wariantu).

Na stronie "Zapisz się na zajęcia" (Prompt 10a/10b/10e), w panelu podsumowania ceny,
wyróżnij wizualnie liczbę zajęć, za które klient dostanie prawo do odrobienia (czyli
liczbę zaznaczonych "nie będę" + już odwołanych przez klub, dla wybranych zajęć w danym
miesiącu). Obecnie ta informacja jest ukryta w zdaniu tekstowym ("Terminy: X będę, Y nie
będę...") i łatwo ją przeoczyć.

Zrób z tego osobny, widoczny element — np. plakietkę/badge z ikoną obok ceny, w stylu
"+Y zajęć do odrobienia", innym kolorem niż reszta podsumowania (spójnym z tym, co już
jest użyte do ostrzeżenia o cenie pełnego miesiąca). Zostaw pełne zdanie z terminami
poniżej jako szczegóły — dodaj coś, co rzuca się w oczy na pierwszy rzut oka, zamiast
chować się w drobnym druku.
```

**Prompt 10g — nie pokazuj formularza zapisów, gdy zgłoszenie na dany miesiąc już istnieje**
```
Przeczytaj spec-klub-fitness.md, sekcję 13.

Popraw stronę "Zapisz się na zajęcia" (Prompt 10a/10b/10e): gdy klient ma już zgłoszenie
(membership) na wybrany miesiąc, NIE pokazuj w ogóle formularza wyboru zajęć poniżej
komunikatu "Masz już zgłoszenie na ten miesiąc." — obecnie formularz nadal się renderuje
pod spodem, co jest mylące (wygląda, jakby można było zgłosić się drugi raz).

Zostaw tylko: komunikat + link "Zobacz szczegóły swojego zgłoszenia" prowadzący do
"Moje zajęcia" (Prompt 12). Formularz wyboru zajęć ma się pokazywać wyłącznie wtedy, gdy
klient NIE ma jeszcze żadnego zgłoszenia na wybrany miesiąc.
```

**Prompt 10h — automatyczne zamykanie zapisów: miesiąc po zakończeniu, dni po ich minięciu**
```
Przeczytaj spec-klub-fitness.md, sekcję 13 i sekcję 4 (zapisy_miesieczne).

Dwie zmiany w logice zapisów na zajęcia (Prompt 10a-10g):

1. MIESIĄC: przy sprawdzaniu, czy zapisy na dany miesiąc są otwarte (Prompt 10d),
   uwzględnij automatyczne zamknięcie: jeśli wybrany miesiąc już się zakończył (ostatni
   dzień tego miesiąca jest wcześniejszy niż dzisiejsza data), traktuj zapisy jako
   ZAMKNIĘTE, niezależnie od ręcznej flagi zapisy_otwarte w bazie. Nie trzeba fizycznie
   zmieniać wartości w bazie (zapisy_otwarte zostaje jak było) — to dodatkowy warunek
   sprawdzany przy każdym wyświetleniu strony zapisów, nie osobne zadanie w tle/cron.

2. POSZCZEGÓLNE DNI: na stronie wyboru zajęć (Prompt 10b), dla dat konkretnych
   wystąpień, które już minęły (data wcześniejsza niż dzisiaj) — NIE pokazuj ich jako
   opcji do zaznaczenia "będę/nie będę". Pokaż je jako informacyjne, wyszarzone "już
   minęło" (podobnie jak już robimy dla zajęć odwołanych przez klub), i NIE licz ich w
   kalkulacji ceny ani w liczbie "tygodni z obecnością" (Prompt 10e) — po prostu nie da
   się ich już wybrać, bo są w przeszłości.

To dotyczy zarówno klienta zapisującego się samodzielnie, jak i admina zapisującego
klienta w jego imieniu (Prompt 17) — jedna wspólna logika dla obu ścieżek.
```

**Prompt 10i — poprawka: liczba wolnych miejsc ma uwzględniać rzeczywiste rezerwacje**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (reservations, class_schedule, class_groups)
i sekcję 13.

Na stronie "Zapisz się na zajęcia" (Prompt 10a), liczba "wolnych miejsc" pokazywana przy
każdych zajęciach obecnie pokazuje wyłącznie limit_miejsc z class_groups, bez odejmowania
rzeczywistej liczby już potwierdzonych rezerwacji (reservations.status=potwierdzona) dla
konkretnych wystąpień w danym miesiącu. Napraw to:

Dla każdego class_group w wybranym miesiącu, policz rzeczywistą liczbę wolnych miejsc
jako MINIMUM z (limit_miejsc − liczba potwierdzonych rezerwacji) po wszystkich
wystąpieniach tego class_group w tym miesiącu — nie średnią ani sumę, tylko najciaśniejszy
termin. Uzasadnienie: klient zapisujący się na cały miesiąc zobowiązuje się do
WSZYSTKICH wystąpień, więc jeśli choć jeden termin jest już pełny, realnie nie ma tam
miejsca na cały miesiąc, nawet jeśli inne terminy tej samej grupy mają wolne miejsca.

Jeśli wynik wynosi 0 lub mniej, pokaż to wyraźnie (np. "Brak wolnych miejsc" z innym
kolorem/wyróżnieniem), zamiast po prostu liczby.

Zweryfikuj to na danych testowych z pliku testowi_klienci.json (po uruchomieniu
test-data:seed) — powinieneś zobaczyć zróżnicowane liczby wolnych miejsc w zależności od
tego, ile testowych klientek faktycznie ma potwierdzone rezerwacje na dane zajęcia.
```

---

## 14. Edycja cen karnetów przez admina

Zawężona wersja punktu z backlogu Fazy 3 — na razie tylko **cena**, reszta atrybutów karnetu
(nazwa, tryb, częstotliwość, sposób liczenia ważności) zostaje jako dane startowe (seed),
edytowalne dopiero w pełnym CRUD w dalszej przyszłości.

**Prompt 11 — edycja ceny karnetów (tylko cena)**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (membership_types) i sekcję 14.

Dodaj w panelu admina prosty widok listy membership_types z możliwością edycji WYŁĄCZNIE
pola cena — reszta pól (nazwa, tryb, sesje_w_tygodniu, liczba_wejsc, okres_waznosci_typ,
okres_waznosci_wartosc) ma być widoczna, ale tylko do odczytu na tym etapie. Zapisz zmianę
ceny od razu po edycji (inline edit albo prosty formularz na wiersz).

Zmiana ceny wpływa TYLKO na nowe karnety zakładane od tego momentu — nie zmieniaj
retroaktywnie ceny już istniejących, opłaconych lub oczekujących na płatność karnetów
(memberships), żeby nie zaburzyć rozliczeń w toku.
```

**Prompt 11a — migawka ceny zapisywana w momencie założenia karnetu**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (memberships: cena_ustalona) i sekcję 14.

To poprawka na przyszłość: dotąd cena karnetu była tylko wyliczana "na żywo" z
membership_types.cena — a to pole może się zmienić (Prompt 11), co retroaktywnie
zniekształcałoby cenę widoczną przy już istniejących, archiwalnych karnetach.

Dodaj do memberships nowe pole: cena_ustalona (decimal) — zapisywane RAZ, w momencie
utworzenia karnetu (Prompt 10b i każde inne miejsce, gdzie membership jest tworzony),
jako migawka ceny obowiązującej w danym momencie (z dopasowanego membership_type,
uwzględniając ewentualne dopasowanie krótszego wariantu z Promptu 10e).

Zaktualizuj wszystkie miejsca w aplikacji, które dotąd pokazywały cenę karnetu przez
relację do membership_type.cena (karta klienta z Promptu 16a/16b, panel admina,
dashboard/"Moje zajęcia" klienta) — mają pokazywać memberships.cena_ustalona zamiast
ceny live z membership_type. Dzięki temu zmiana ceny w cenniku nigdy nie wpłynie na to,
co widać przy już istniejących, opłaconych lub archiwalnych karnetach.

Dla rekordów memberships, które już istnieją w bazie z testów — uzupełnij cena_ustalona
jednorazowo aktualną ceną z ich membership_type (to i tak dane testowe).
```

---

## 15. Podgląd własnego zgłoszenia (klient) — "Moje zajęcia"

**Prompt 12 — strona "Moje zajęcia" dla klienta**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (memberships, membership_class_groups,
reservations, makeup_credits) i sekcję 13.

Dodaj w panelu klienta stronę "Moje zajęcia" pokazującą jego aktualne zgłoszenie na
bieżący/nadchodzący miesiąc (jeśli istnieje): wybrane zajęcia (class_groups), status
płatności karnetu (payments.status), status każdej rezerwacji (reservations.status) wraz
z datami, oraz licznik zajęć do odrobienia (z Promptu 10c — możesz go tu przenieść/
zlinkować zamiast duplikować logiki).

Podlinkuj tę stronę z komunikatu "Masz już zgłoszenie na ten miesiąc." pokazywanego przy
próbie ponownego zapisu (Prompt 10b) — np. link "Zobacz szczegóły" prowadzący właśnie
tutaj.

Jeśli klient nie ma jeszcze żadnego zgłoszenia na dany miesiąc, pokaż zachętę do
zapisania się (link do strony z Promptu 10a).
```

**Prompt 12a — wizualne wyszarzenie minionych zajęć**
```
Przeczytaj spec-klub-fitness.md, sekcję 15.

Na stronie "Moje zajęcia" (Prompt 12), oprócz istniejącego dopisku "Zajęcia odbyły się"
przy zajęciach z przeszłości, wyszarz wizualnie CAŁY wiersz/kartę takich zajęć (np.
zmniejszona nieprzezroczystość, jaśniejszy tekst) — tak, żeby klientka od razu, na
pierwszy rzut oka, odróżniała minione zajęcia od nadchodzących, bez czytania każdego
dopisku osobno. Zajęcia nadchodzące zostają w pełnej, normalnej kolorystyce.
```

---

## 16. Faza 2, krok 4 — potwierdzanie rezerwacji i limit miejsc/waitlista

To jest domknięcie "kluczowej reguły" z sekcji 3 i 4: rezerwacja jest potwierdzona
dopiero po zaksięgowaniu wpłaty, a kolejność na liście/liście oczekujących wynika z
daty zaksięgowania płatności, nie zgłoszenia. Do tej pory mieliśmy osobno: rezerwacje
ze statusem `oczekuje_platnosci` (z Promptu 10b) i ręczne odhaczanie płatności (z Fazy 1,
Prompt 5) — ale nic ich ze sobą nie łączyło. Ten krok to naprawia.

**Prompt 13 — potwierdzanie rezerwacji przy zaksięgowaniu płatności + limit miejsc/waitlista**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (uwaga o kolejności wg daty zaksięgowania) i
sekcję 16.

Rozbuduj akcję "oznacz płatność jako zaksięgowana" (z Fazy 1, Prompt 5) o:
1. Ustaw payments.data_zaksiegowania = teraz (jeśli jeszcze nie ustawione).
2. Znajdź wszystkie reservations powiązane z tym samym membership_id, które mają status
   oczekuje_platnosci.
3. Dla każdej z nich (w kolejności dat zajęć rosnąco), sprawdź limit miejsc zajęć
   (class_schedule → class_group → limit_miejsc) — policz obecną liczbę reservations
   ze statusem potwierdzona dla tego samego class_schedule_id:
   - jeśli jest wolne miejsce: ustaw status = potwierdzona, data_potwierdzenia =
     payments.data_zaksiegowania
   - jeśli brak miejsca: ustaw status = waitlist, data_potwierdzenia =
     payments.data_zaksiegowania (data zaksięgowania mimo to zapisana — to ona decyduje
     o kolejności na liście oczekujących względem innych klientów, zgodnie z
     regulaminem pkt 36)
4. Pokaż adminowi krótkie podsumowanie po zaksięgowaniu płatności (np. "3 zajęcia
   potwierdzone, 1 na liście oczekujących: [nazwa zajęć, data]").

Na razie NIE implementuj jeszcze promowania z listy oczekujących po zwolnieniu miejsca
(np. gdy ktoś anuluje już potwierdzoną rezerwację) — nie mamy jeszcze takiej ścieżki
anulowania po stronie klienta. To osobny, kolejny krok, po tym jak ten zadziała.
```

**Prompt 13a — panel admina: podgląd listy zapisanych/oczekujących per zajęcia**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (reservations) i sekcję 16.

Dodaj w panelu admina, w widoku konkretnego wystąpienia zajęć (class_schedule) w
kalendarzu miesięcznym (z Promptu 8a), listę zapisanych klientów: imię i nazwisko,
status rezerwacji (potwierdzona/waitlist/oczekuje_platnosci), data zgłoszenia, data
potwierdzenia (jeśli jest). Klienci na liście oczekującej wyraźnie oznaczeni (np.
"Lista oczekujących (2)") i posortowani wg daty potwierdzenia rosnąco — czyli kto z tej
grupy pierwszy zapłacił, ten wyżej na liście oczekujących.
```

---

---

## 17. Faza 2, krok 5 — odwoływanie rezerwacji przez klienta i promowanie z waitlisty

To domyka pętlę rezerwacji odłożoną w Prompcie 13 ("nie mamy jeszcze ścieżki anulowania
po stronie klienta"). Bez tego lista oczekujących nigdy się nie porusza — nikt nie
dostaje zwolnionego miejsca.

**Prompt 14 — klient odwołuje potwierdzoną rezerwację**
```
Przeczytaj spec-klub-fitness.md, sekcję 8 (regulamin: pkt 15-16, odwołanie min. 1h przed
zajęciami) i sekcję 4 (reservations, makeup_credits).

Na stronie "Moje zajęcia" (Prompt 12) dodaj przycisk "Odwołaj" przy każdej nadchodzącej
rezerwacji ze statusem potwierdzona (tylko dla zajęć, które jeszcze się nie odbyły — nie
pokazuj przycisku przy zajęciach z przeszłości). Po kliknięciu:

1. Jeśli do rozpoczęcia zajęć zostało co najmniej 1 godzina: ustaw reservation.status =
   odwolana i utwórz makeup_credit (wygasa_koniec_miesiaca = true, wykorzystany = false,
   source_reservation_id = ta rezerwacja). Pokaż potwierdzenie: "Zajęcia odwołane, masz
   teraz prawo do odrobienia w tym miesiącu."
2. Jeśli zostało mniej niż 1 godzina: przed odwołaniem pokaż wyraźne ostrzeżenie —
   "Zgodnie z regulaminem, odwołanie później niż godzinę przed zajęciami nie daje prawa
   do odrobienia" — z opcją potwierdzenia (odwołuje miejsce, ALE bez makeup_credit) albo
   wycofania się.

Nie implementuj jeszcze promowania kogoś z listy oczekujących po zwolnieniu miejsca —
to osobny krok (Prompt 14a), żeby nie łączyć dwóch rzeczy w jednym prompcie.
```

**Prompt 14a — promowanie z listy oczekujących po zwolnieniu miejsca**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (uwaga o kolejności wg daty zaksięgowania) i
sekcję 17.

Po odwołaniu rezerwacji przez klienta (Prompt 14), sprawdź czy dla tego samego
class_schedule_id istnieje ktoś ze statusem waitlist. Jeśli tak, znajdź osobę z
najwcześniejszą data_potwierdzenia (czyli kto pierwszy z listy oczekujących
faktycznie zapłacił — regulamin pkt 36) i zmień jej reservation.status na potwierdzona.

Napisz tę logikę jako reużywalną metodę/serwis (nie wklejaj jej bezpośrednio w kontroler
odwołania) — w przyszłości będzie prawdopodobnie wywoływana też z innych miejsc (np. gdy
admin cofnie zaksięgowanie płatności).

Na tym etapie NIE wysyłamy żadnego powiadomienia promowanej osobie (brak automatycznych
maili w MVP) — zobaczy zaktualizowany status przy następnym wejściu na "Moje zajęcia".
```

**Prompt 14b — zmiana nazewnictwa: "zwolnienie miejsca" zamiast "odwołanie"**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (status rezerwacji: zwolnione) i sekcję 17.

Ujednolić nazewnictwo w całej aplikacji (kod, UI, komunikaty) — zamiast "odwołanie
zajęć przez klienta" używamy terminu wprost z regulaminu: "zwolnienie miejsca"
(regulamin, pkt 16). Konkretnie:

1. Zmień wartość statusu rezerwacji z "odwolana" na "zwolnione" (migracja zmieniająca
   wartości w bazie + aktualizacja wszystkich miejsc w kodzie, które się do niej
   odwołują — logika z Promptu 10b, Promptu 14, Promptu 14a, dashboard klienta,
   panel admina).
2. Przycisk "Odwołaj" na stronie "Moje zajęcia" (Prompt 14) zmień na "Zwolnij miejsce".
3. Komunikat "Zajęcia odwołane, masz teraz prawo do odrobienia" zmień na "Miejsce
   zwolnione, masz teraz prawo do odrobienia w tym miesiącu."
4. Wszędzie, gdzie w UI (panel admina, panel klienta) wyświetlany jest status rezerwacji
   "odwołana", zmień etykietę na "zwolnione".

WAŻNE: to NIE dotyczy statusu class_schedule (planowane/odwolane) — to osobna rzecz
(admin odwołuje CAŁE zajęcia dla wszystkich zapisanych), zostaje bez zmian. Zmiana
dotyczy WYŁĄCZNIE statusu pojedynczej rezerwacji klienta.
```

---

## 18. Ikony i oznaczenia wizualne typów zajęć

**Prompt 15 — ikony dla typów zajęć**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (class_types: kolor) i sekcję 18.

Dodaj do class_types nowe pole: ikona (string — nazwa ikony z biblioteki ikon). Jeśli w
projekcie nie ma jeszcze żadnej biblioteki ikon, zainstaluj lucide-vue-next (lekka,
duży zestaw pasujących ikon: hantle/ciężarki, serce/puls, nuty, stopa/bieg itp.).

Rozszerz formularz dodawania/edycji typu zajęć (Prompt 6a/6b) o wybór ikony — prosty
picker/grid z kilkunastoma sensownymi ikonami do wyboru (np. hantle dla zajęć siłowych,
serce-puls dla cardio/HIIT, nuty dla tanecznych, stopa dla ogólnych/mix). Ustaw sensowny
domyślny wybór dla nowo tworzonych typów, a dla już istniejących (Body Pump, TBC, HIIT
itd.) dobierz pasujące ikony i zapisz je w seederze/migracji danych.
```

**Prompt 15a — kwadracik z ikoną zamiast kropki w całej aplikacji**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (class_types: kolor, ikona) i sekcję 18.

Wszędzie w aplikacji, gdzie obok nazwy zajęć pokazywana jest kolorowa kropka (wzorzec
tygodniowy z Promptu 7, kalendarz miesięczny z Promptu 8a, strona "Zapisz się na zajęcia"
z Promptu 10a, strona "Moje zajęcia" z Promptu 12) — zamień okrągłą kropkę na mały
kwadracik/plakietkę (zaokrąglony róg, nie koło) w kolorze typu zajęć, z ikoną tego typu
zajęć w środku (biała/kontrastowa ikona na kolorowym tle).

Chodzi o to, żeby nie wyglądało to jak wskaźnik statusu (zielony/czerwony kojarzy się z
"aktywne/nieaktywne"), tylko jak neutralna etykieta wizualna danego typu zajęć — kolor +
ikona razem, w jednym miejscu, a nie osobno.
```

---

## 19. Karta klienta jako centralny widok (dla admina)

**Prompt 16 — klikalne nazwiska prowadzące do karty klienta**
```
Przeczytaj spec-klub-fitness.md, sekcję 12 (karta klienta, /admin/clients/{id}) i
sekcję 19.

W panelu admina, wszędzie gdzie wyświetlane jest imię i nazwisko klienta na jakiejkolwiek
liście (lista zapisanych/oczekujących przy konkretnych zajęciach z Promptu 13a, lista
klientów z Promptu 4, i wszelkie inne miejsca, gdzie klient pojawia się po imieniu i
nazwisku) — zamień to na link prowadzący do jego karty klienta (/admin/clients/{id}).
```

**Prompt 16a — rozbudowa karty klienta o pełną historię aktywności**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (reservations, makeup_credits, payments) i
sekcję 19.

Rozbuduj kartę klienta (Prompt 9, dotąd: dane podstawowe, dostęp do konta, status
członkostwa, przypisywanie karnetu, płatności) o pełny przegląd jego aktywności, w
czytelnych, osobnych sekcjach na tej samej stronie:

1. "Zapisy na zajęcia" — lista wszystkich jego reservations (bieżący i poprzednie
   miesiące), z: nazwą i datą zajęć, statusem (potwierdzona/waitlist/zwolnione/odrobiona),
   datą zgłoszenia i datą potwierdzenia. Nadchodzące/najnowsze na górze.
2. "Zajęcia do odrobienia" — lista makeup_credits tego klienta (data źródłowej
   rezerwacji, czy wykorzystany, czy już wygasł).
3. "Historia płatności" — jeśli już istnieje na karcie klienta z wcześniejszych promptów,
   upewnij się, że jest na tej samej stronie w osobnej sekcji, a nie oddzielnie.

Cel: admin ma tu widzieć "wszystko, co wiadomo o kliencie" w jednym miejscu, bez
przeskakiwania między ekranami.
```

**Prompt 16b — zakładki miesięcy i podsumowanie tygodniowe na karcie klienta**
```
Przeczytaj spec-klub-fitness.md, sekcję 19 (karta klienta) i sekcję 13 (widok "wybrane
zajęcia co tydzień" u klienta).

Rozbuduj kartę klienta (Prompt 16a) o dwie rzeczy:

1. Nad listą "Zapisy na zajęcia" dodaj sekcję "Wybrane zajęcia (co tydzień)" — dokładnie
   taki sam widok, jaki klientka widzi na swojej stronie "Moje zajęcia" (Prompt 12): dzień
   tygodnia, godzina, plakietka typu zajęć (kolor + ikona, z Promptu 15a). To pokazuje
   adminowi w skrócie, na jaki wzorzec tygodniowy klientka jest zapisana w danym
   miesiącu, bez przewijania całej listy dat.

2. Dodaj zakładki miesięcy nad sekcją "Zapisy na zajęcia" — tak jak już mamy na stronie
   "Zapisz się na zajęcia" (Prompt 10a): zakładki typu "Wrzesień 2026", "Październik
   2026". Domyślnie otwarty ma być bieżący/aktywny miesiąc klientki. Wcześniejsze
   miesiące (archiwalne) też mają być dostępne do przejrzenia — ich lista zapisów, cena
   i status płatności z tamtego okresu — wyłącznie do odczytu, bez możliwości edycji.
```

**Prompt 16c — potwierdzenie przy dezaktywacji klienta**
```
Przeczytaj spec-klub-fitness.md, sekcję 19 (karta klienta).

Na karcie klienta przycisk "Dezaktywuj" (zmiana clients.status na nieaktywny) ma
wymagać potwierdzenia w oknie/alercie przed wykonaniem akcji — np. "Czy na pewno chcesz
dezaktywować tego klienta?" z przyciskami Potwierdź/Anuluj. Dopiero po potwierdzeniu
wykonaj zmianę statusu. To proste zabezpieczenie przed przypadkowym kliknięciem.
```

**Prompt 16d — sortowanie "Wybrane zajęcia" wg dni tygodnia**
```
Przeczytaj spec-klub-fitness.md, sekcję 15 (Moje zajęcia) i sekcję 19 (karta klienta,
Prompt 16b).

Wszędzie, gdzie wyświetlana jest lista "Wybrane zajęcia (co tydzień)" — strona klienta
"Moje zajęcia" (Prompt 12) oraz karta klienta w panelu admina (Prompt 16b) — posortuj ją
wg kolejności dni tygodnia zaczynając od poniedziałku (Poniedziałek, Wtorek, Środa,
Czwartek, Piątek), zamiast obecnej, przypadkowej kolejności.
```

**Prompt 16e — admin może zmienić typ/cenę już istniejącego karnetu**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (memberships: zmodyfikowane_przez_id,
zmodyfikowane_at, notatka_admina) i sekcję 19 (Historia karnetów na karcie klienta).

Na karcie klienta, przy istniejącym karnecie w "Historii karnetów" dodaj przycisk
"Zmień karnet" (obok już istniejącego "Dodaj płatność"). Otwiera prosty formularz:
- wybór innego membership_type z listy (zmienia cena_ustalona na cenę nowego typu,
  edytowalną ręcznie — do obsługi indywidualnych rabatów)
- opcjonalne pole tekstowe "notatka" (np. "rabat świąteczny")

Po zapisaniu: zaktualizuj membership_type_id i cena_ustalona na karnecie, ustaw
zmodyfikowane_przez_id = zalogowany admin, zmodyfikowane_at = teraz, notatka_admina =
wpisana treść (jeśli podana).

Jeśli liczba sesje_w_tygodniu nowego typu różni się od liczby aktualnie wybranych przez
klientkę zajęć (membership_class_groups) — pokaż ostrzeżenie: "Liczba wybranych zajęć
(X) nie zgadza się z nowym typem karnetu (Y/tydzień)" z linkiem do ekranu zapisów tej
klientki (Prompt 17), żeby admin mógł to ręcznie doregulować. NIE blokuj zapisu — to
tylko informacja, admin decyduje.

Nie zmieniaj automatycznie już zarejestrowanych płatności (payments) — to osobna sprawa,
rozliczana ręcznie przez admina jeśli trzeba (np. zwrot różnicy).

WAŻNE — widoczność, nie tylko zapis w bazie: na liście "Historia karnetów" (ta sama,
na której jest przycisk "Zmień karnet"), przy karnecie który ma wypełnione
zmodyfikowane_przez_id, pokaż wyraźną plakietkę/etykietę, np. "Zmieniono ręcznie" z
ikoną — widoczną OD RAZU na liście, bez klikania w szczegóły. Po najechaniu/kliknięciu
pokaż kto i kiedy zmienił oraz notatkę (jeśli była). Chodzi o to, żeby admin (nawet
inny niż ten, który dokonał zmiany) od razu widział, że coś tu odbiega od standardu, a
nie musiał się tego domyślać albo sprawdzać osobno.
```

**Prompt 16f — bardziej widoczne oznaczenie miesiąca w historii karnetów**
```
Przeczytaj spec-klub-fitness.md, sekcję 19 (Historia karnetów na karcie klienta).

W sekcji "Historia karnetów" na karcie klienta, miesiąc którego dotyczy dany karnet
(obecnie widoczny jako mały, szary tekst "Okres: 2026-09-01 → 2026-09-30") pokaż w
bardziej widocznej formie — np. jako plakietkę/nagłówek "Wrzesień 2026" obok nazwy typu
karnetu, zamiast chować to w drobnym druku pod spodem.
```

---

## 20. Admin zapisuje klienta na zajęcia (w jego imieniu)

Nie każda klientka ogarnie samodzielny zapis przez panel — część i tak będzie zgłaszać
się do właścicielki bezpośrednio (SMS, Messenger, na miejscu w klubie). Zamiast wymuszać
samoobsługę, admin ma robić to za nie, dokładnie tym samym mechanizmem co klientka
używa sama — żeby nie utrzymywać dwóch osobnych ścieżek z tą samą logiką biznesową.

**Prompt 17 — admin zapisuje klienta na zajęcia (reużycie flow klienta)**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (memberships: zarejestrowane_przez_id) i
sekcję 13 (cała logika zapisów: Prompty 10a-10g).

Dodaj na karcie klienta (Prompt 9/16a) przycisk "Zapisz na zajęcia", który przenosi
admina do TEGO SAMEGO ekranu wyboru zajęć, jakiego klient używa samodzielnie (Prompt
10a/10b/10e/10f/10g) — ta sama logika kalkulacji ceny, wybór class_groups, zaznaczanie
"będę/nie będę", automatyczne dopasowanie krótszego wariantu itd. — z tą różnicą, że
kontekstem jest klient wskazany z karty klienta, a nie zalogowany użytkownik.

Zrealizuj to jako REUŻYCIE istniejącego komponentu/kontrolera z parametrem client_id
(zamiast auth()->user()), a nie kopiowanie kodu na nowo — jeden wspólny mechanizm dla
obu ścieżek (klient zapisuje siebie, admin zapisuje klienta), żeby uniknąć rozjazdu
logiki w przyszłości, gdy któraś z reguł się zmieni.

Dodaj do memberships pole zarejestrowane_przez_id: ustaw je automatycznie na ID
zalogowanego admina/trenera, gdy to on wykonuje zapis; zostaw NULL, gdy robi to sam
klient. Na razie NIE pokazuj tej informacji nigdzie w UI — samo zapisanie w bazie
wystarczy na tym etapie, może się przydać do statystyk później.
```

---

## 21. Reset hasła klienta bez wysyłki maili

Ten sam powód co przy aktywacji konta (sekcja 12): świadomie nie mamy skonfigurowanej
wysyłki maili w MVP. Domyślna strona Breeze "zapomniałem hasła" nie może zadziałać bez
SMTP — więc budujemy analogiczny mechanizm ręcznego linku, zamiast konfigurować mailer.

**Prompt 18 — link do zresetowania hasła generowany przez admina**
```
Przeczytaj spec-klub-fitness.md, sekcję 12 (flow aktywacji konta — link generowany przez
admina, bez automatycznych maili) i sekcję 21.

Zaimplementuj:
1. Na karcie klienta (Prompt 9/16a) dodaj przycisk "Wygeneruj link do zresetowania
   hasła" — tworzy podpisywany link (Laravel signed URL, ważny np. 24h), pokazywany
   adminowi do skopiowania (analogicznie do linku aktywacyjnego z Promptu 9).
2. Publiczną stronę pod tym linkiem: prosty formularz nowego hasła z potwierdzeniem
   (bez regulaminu/oświadczenia zdrowotnego — to już zaakceptowane wcześniej przy
   aktywacji, ten link dotyczy tylko zmiany hasła).
3. Po ustawieniu nowego hasła: zaloguj klienta automatycznie i przekieruj do jego
   panelu.
4. Wyłącz/ukryj domyślną stronę Breeze "Forgot your password?" (formularz z adresem
   e-mail) — ona i tak nie działa bez skonfigurowanego mailera, więc lepiej jej nie
   pokazywać niż zostawić coś niedziałającego. Na stronie logowania, w miejscu linku
   "Forgot your password?", pokaż tekst po polsku: "Zapomniałeś hasła? Skontaktuj się
   z klubem, żeby dostać link do zresetowania."

Na tym etapie dotyczy to tylko klientów. Reset hasła admina/trenera zostaw poza
zakresem — przy jednym koncie admina można to na razie zrobić ręcznie przez
`sail artisan tinker`, jeśli zajdzie potrzeba.
```

---

## 22. Przebudowa pulpitu admina

Pierwotny dashboard (Faza 1, Prompt 5) powstał, zanim reszta systemu istniała — miał
tylko "kończące się karnety", co nie ma sensu przy karnetach przypiętych do miesiąca
kalendarzowego (wszystkie kończą się tego samego dnia). Poniższe prompty zastępują go
czymś, co faktycznie odciąża codzienną pracę admina/właścicielki, wykorzystując
mechanizmy, które już zbudowaliśmy (płatności, zapisy, waitlista, makeup_credits).

**Prompt 19 — pulpit admina: płatności i cykl miesiąca**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (payments, reservations, zapisy_miesieczne)
i sekcję 22.

Przebuduj dashboard admina (pierwotnie z Fazy 1, Prompt 5) — usuń nieaktualny widget
"karnety kończące się w X dni". Dodaj w to miejsce:

1. "Niezaksięgowane płatności" — lista klientów ze statusem payments.status=oczekuje,
   z liczbą dni od daty zgłoszenia (im dłużej czeka, tym bardziej widoczne/wyżej na
   liście). Link do karty klienta przy każdej pozycji.
2. "Rezerwacje bez opłaty tuż przed zajęciami" — reservations ze statusem
   oczekuje_platnosci, gdzie do rozpoczęcia zajęć zostało mniej niż 24h — wyróżnij
   wizualnie (np. czerwony akcent), to sygnał ostrzegawczy.
3. "Zapisy na [najbliższy miesiąc]" — status otwarte/zamknięte (z zapisy_miesieczne),
   ze skrótem "Otwórz zapisy" wprost z pulpitu, jeśli jeszcze zamknięte — bez
   przechodzenia do widoku grafiku.
4. "Kto jeszcze nie zapisał się na [najbliższy miesiąc]" — lista aktywnych klientów
   (clients.status=aktywny), którzy NIE mają membership na ten miesiąc. Pokaż tylko,
   gdy zapisy na ten miesiąc są już otwarte (inaczej lista byłaby po prostu wszystkimi
   klientami, bezużyteczna).
```

**Prompt 19a — pulpit admina: obłożenie zajęć i konta klientów**
```
Przeczytaj spec-klub-fitness.md, sekcję 4 (class_schedule, makeup_credits, clients) i
sekcję 22.

Dodaj do dashboardu admina (Prompt 19):

1. "Zajęcia z niskim obłożeniem w tym tygodniu" — wystąpienia z class_schedule w
   najbliższych 7 dniach, gdzie liczba potwierdzonych rezerwacji jest niska względem
   limitu miejsc (np. poniżej 30% zapełnienia — dobierz sensowny próg, jeśli nie masz
   lepszego pomysłu). Pokaż nazwę zajęć, datę, liczbę zapisanych/limit.
2. "Lista oczekujących łącznie" — suma reservations ze statusem waitlist we wszystkich
   nadchodzących zajęciach, z rozbiciem na konkretne zajęcia (np. "3 osoby: Środa Fit
   Dance (2), Piątek HIIT (1)").
3. "Klientki bez aktywowanego konta" — clients, gdzie zaproszenie_wykorzystane_at jest
   puste (jeszcze nie kliknęły linku aktywacyjnego). Link do karty klienta, żeby łatwo
   wygenerować/przypomnieć link ponownie.
4. "Zajęcia do odrobienia, które niedługo wygasną" — makeup_credits, gdzie
   wygasa_koniec_miesiaca=true, wykorzystany=false, a do końca miesiąca zostało mało
   dni (np. 7) — z imieniem klienta, żeby admin mógł przypomnieć.
```

**Prompt 19b — skróty szybkich akcji na pulpicie**
```
Przeczytaj spec-klub-fitness.md, sekcję 22.

Dodaj na górze dashboardu admina (nad widgetami z Promptu 19/19a) pasek szybkich akcji —
przyciski prowadzące bezpośrednio do: "Dodaj klienta" (Prompt 4), "Zarządzaj grafikiem"
(Prompt 7/8a), "Otwórz zapisy" (Prompt 10d — pokaż ten przycisk tylko, gdy zapisy na
najbliższy miesiąc są akurat zamknięte, żeby nie dublować się z widgetem z Promptu 19).
```

Kolejność wdrożenia: 19 → 19a → 19b. Testuj po każdym — łatwiej zauważyć, że np. próg
"niskiego obłożenia" jest źle dobrany, zanim dołożysz kolejne widgety na to samo miejsce.

---

## 23. Strona główna przed logowaniem

Prosta, dedykowana strona powitalna pod głównym adresem, zamiast domyślnej strony
Laravela. Zaakceptowany projekt: ciemne tło, złote akcenty, kaligraficzne logo "eMCeFit",
hasło klubu i przycisk logowania — bez dodatkowych sekcji (uproszczone na życzenie,
tylko hero).

**Prompt 20 — strona główna eMCeFit**
```
Przeczytaj spec-klub-fitness.md, sekcję 23.

Zastąp domyślną stronę powitalną Laravela (widoczną teraz pod głównym adresem "/")
prostą, dedykowaną stroną klubu, dostępną publicznie (bez logowania):

Wygląd:
- Ciemne tło (np. #181310)
- Logo "eMCeFit" wyśrodkowane, kursywą, w kolorze złota (#d4af6a) — użyj czcionki
  szeryfowej kursywy (np. Google Fonts "Cormorant Garamond", styl italic), pod spodem
  mały podpis "STUDIO FITNESS" (małe litery odstępy, przygaszony kolor)
- Hasło klubu: "Twój ruch po zdrowie. Twój ruch po życie w formie." (jasny, kremowy
  kolor tekstu)
- Podpis pod spodem: "Zawsze jest odpowiedni czas na ruch w dobrym kierunku — w kierunku
  eMCeFit." (mniejszy, przygaszony)
- Przycisk "Zaloguj się" (złote tło, ciemny tekst, zaokrąglone rogi), prowadzący do
  strony logowania (/login)
- Całość wyśrodkowana pionowo i poziomo, dużo światła/przestrzeni wokół (spory padding)

To ma być JEDYNA sekcja na tej stronie — bez nawigacji, bez dodatkowych bloków poniżej,
tylko ten hero na cały ekran. Strona ma działać niezależnie od tego, czy ktoś jest
zalogowany (goście widzą ją zawsze pod "/", zalogowani użytkownicy mogą być z niej
przekierowywani do swojego panelu — Twoja decyzja, co jest bardziej naturalne w tym
stosie).
```

---

## 24. Poprawka: makeup_credits nie powinny powstawać dla dat poza zakresem skróconego karnetu

**Błąd:** gdy Prompt 10e wykryje, że klient pomija całe tygodnie i dopasuje krótszy
wariant karnetu (np. "2x/tydzień — 2 tygodnie" zamiast miesięcznego), logika tworzenia
rezerwacji z Promptu 10b nadal tworzy rezerwacje ze statusem "zwolnione" +
makeup_credit dla WSZYSTKICH odznaczonych dat w całym miesiącu — łącznie z tymi, które
wypadają w tygodniach całkowicie POZA wyliczonym, skróconym okresem karnetu
(data_od–data_do). To błąd: te tygodnie nigdy nie były częścią karnetu klienta, więc
nie ma tu żadnej "nieobecności" do odrobienia — po prostu nie dotyczą go w ogóle.

**Prawidłowe zachowanie:**
- Data w tygodniu, który jest w zakresie [data_od, data_do] karnetu, ale pojedyncze
  zajęcia w tym tygodniu zostały odznaczone → rezerwacja "zwolnione" + makeup_credit
  (bez zmian, to działa poprawnie)
- Data w tygodniu **całkowicie poza** zakresem [data_od, data_do] wyliczonego karnetu
  (czyli tydzień, który spowodował przejście na krótszy wariant) → **NIE twórz w ogóle
  żadnej rezerwacji** dla tej daty — ani "potwierdzona", ani "zwolnione". Ta data po
  prostu nie dotyczy tego karnetu.

**Prompt 21 — napraw tworzenie rezerwacji, żeby respektowało wyliczony zakres karnetu**
```
Przeczytaj spec-klub-fitness.md, sekcję 24 i sekcję 13 (Prompt 10b, Prompt 10e).

W logice tworzenia rezerwacji przy zgłoszeniu zapisu (Prompt 10b, uwzględniająca
dopasowanie krótszego wariantu z Promptu 10e): PRZED utworzeniem jakichkolwiek
reservations, sprawdź dla każdej daty wystąpienia zajęć, czy mieści się w wyliczonym
zakresie [data_od, data_do] tego konkretnego karnetu (ten zakres jest już wyliczany w
Prompcie 10e — użyj go, nie licz go drugi raz).

- Jeśli data jest W zakresie: zachowanie bez zmian — "będę" tworzy reservation
  potwierdzona/oczekuje_platnosci, "nie będę" lub już odwołane przez klub tworzy
  reservation zwolnione + makeup_credit.
- Jeśli data jest POZA zakresem (należy do tygodnia, który spowodował przejście na
  krótszy wariant): NIE twórz żadnej rezerwacji dla tej daty, niezależnie od tego, czy
  była zaznaczona jako "będę" czy "nie będę" — po prostu ją pomiń, nie dotyczy tego
  karnetu.

Znajdź i popraw wszystkie miejsca, gdzie mogła powstać ta pomyłka — łącznie ze
sprawdzeniem, czy licznik "zajęć do odrobienia" (Prompt 10c) i plakietka na ekranie
zapisów (Prompt 10f) też przestają nadliczać te przypadki po tej poprawce.

Napisz krótki test/scenariusz weryfikacyjny (może być ręczny, opisany w odpowiedzi dla
mnie) odtwarzający dokładnie sytuację: klient wybiera 2 zajęcia/tydzień, odznacza całe
dwa ostatnie tygodnie miesiąca — sprawdź, że licznik "do odrobienia" pokazuje 0, a nie 4.
```

**Prompt 21a — napraw widget "Kto jeszcze nie zapisał się" na pulpicie, żeby respektował status zapisów**
```
Przeczytaj spec-klub-fitness.md, sekcję 22 (Prompt 19, punkt 4).

Sprawdź widget "Kto jeszcze nie zapisał się na [najbliższy miesiąc]" na pulpicie admina.
Zgodnie ze specyfikacją (Prompt 19, punkt 4) powinien pokazywać się WYŁĄCZNIE, gdy
zapisy na dany miesiąc są otwarte (zapisy_miesieczne.zapisy_otwarte = true, z
uwzględnieniem automatycznego zamknięcia z Promptu 10h). Jeśli obecnie pokazuje się
niezależnie od tego statusu — to błąd, popraw warunek wyświetlania.
```

---

## 25. Usunięcie brandingu Laravela i poprawka autorstwa

**Prompt 22 — logo eMCeFit zamiast logo Laravela, poprawka autorstwa**
```
Przeczytaj spec-klub-fitness.md, sekcję 25.

1. Znajdź wszystkie miejsca, gdzie pojawia się domyślne logo Laravela (zwykle komponent
   ApplicationLogo w layoutach Breeze) — nawigacja panelu admina, panelu klienta, strony
   logowania/rejestracji/resetu hasła, favicon. Zamień je na prosty tekstowy/graficzny
   znak "eMCeFit" spójny ze stylem strony głównej (Prompt 20 — złoty kursywny napis na
   ciemnym tle w miejscach, gdzie to pasuje, albo prostsza wersja tekstowa w miejscach
   z jasnym tłem, np. w nawigacji panelu admina).

2. Sprawdź całe repozytorium pod kątem jakichkolwiek wzmianek, że autorem/twórcą kodu
   jest Claude, Anthropic, czy podobne (meta tagi w HTML, plik README.md, pole "authors"
   w composer.json, pole "author" w package.json, komentarze w kodzie w stylu "Generated
   by..." itp.) i zamień je na: Kamila Michalak. Jeśli jakieś z tych pól nie istnieją
   (np. nie ma jeszcze pola authors w composer.json), nie musisz ich sztucznie dodawać —
   popraw tylko to, co faktycznie istnieje.

Pokaż mi na koniec listę plików, w których dokonałeś zmian, żebym mogła szybko
zweryfikować.
```

---

## 26. Blokada zapisu na zajęcia bez wolnych miejsc

**Problem (zgłoszony przez właścicielkę przy testach):** system przyjmował zgłoszenie
także na zajęcia, na których nie było już wolnych miejsc. Klient dostawał komunikat
"zajęcia do opłacenia, po zaksięgowaniu rezerwacja zostanie potwierdzona", płacił — a
po zaksięgowaniu wpłaty i tak lądował na liście oczekujących (Prompt 13). Czyli płacił
za miejsce, którego klub nie może mu dać.

**Decyzja właścicielki (2026-10-12) — opcja A:**
- "Brak wolnych miejsc" = lista **potwierdzonych** (opłaconych) jest pełna. Zgłoszenia
  bez zaksięgowanej wpłaty nadal NIE zajmują miejsca — regulamin pkt 35–37 bez zmian
  (o miejscu decyduje kolejność wpłat).
- Klient **nie może** zaznaczyć ani wysłać zgłoszenia na zajęcia bez wolnych miejsc —
  blokada w interfejsie ORAZ po stronie serwera.
- Admin zapisujący klienta w jego imieniu (Prompt 17) **może** zapisać mimo braku miejsc
  (świadomy wyjątek) — widzi wyraźne ostrzeżenie, że klient po wpłacie trafi na listę
  oczekujących.
- Przy zajęciach z wolnymi miejscami, na które są już nieopłacone zgłoszenia, pokazujemy
  obie liczby, np. "3 wolne miejsca · 5 osób czeka na zaksięgowanie wpłaty" — żeby
  klient widział ryzyko wyścigu o ostatnie miejsca.

**Prompt 23 — blokada zapisu na pełne zajęcia + informacja o nieopłaconych zgłoszeniach**
```
Przeczytaj spec-klub-fitness.md, sekcję 26, sekcję 13 (Prompt 10i) i sekcję 16.

1. Liczenie wolnych miejsc (Prompt 10i) zostaje: minimum z (limit_miejsc − potwierdzone)
   po wystąpieniach danego class_group w miesiącu — ale tylko po wystąpieniach, które
   klient może jeszcze wybrać (nie minione, nie odwołane przez klub). Pełny termin, który
   już minął, nie może blokować zapisu na resztę miesiąca.
2. Dodaj liczbę osób czekających na zaksięgowanie wpłaty per class_group (różni klienci
   z rezerwacją oczekuje_platnosci na te same wystąpienia) i pokaż ją przy zajęciach,
   gdy są wolne miejsca.
3. Klient: zajęcia z 0 wolnych miejsc są niewybieralne (wyszarzony checkbox +
   "Brak wolnych miejsc"). Serwer odrzuca zgłoszenie zawierające takie zajęcia z
   czytelnym komunikatem, nawet jeśli ktoś obejdzie interfejs.
4. Admin w imieniu klienta: może zaznaczyć pełne zajęcia, ale widzi ostrzeżenie
   "grupa pełna — po wpłacie klient trafi na listę oczekujących".
5. Testy: zgłoszenie na pełne zajęcia odrzucone dla klienta, przyjęte dla admina;
   minione pełne wystąpienie nie blokuje; licznik oczekujących na płatność.
```

## Wolne miejsca: odrabianie i karnet otwarty (17.11.2026)

Ustalone z Kamilą:
- **Odrobienie** (makeup_credit): klientka zajmuje wolne miejsce na **dowolnych** zajęciach w bieżącym miesiącu, do samego startu zajęć. Działa niezależnie od okna zapisów.
- **Karnet otwarty**: ten sam mechanizm — każde wejście to jedno zajęte wolne miejsce, do wyczerpania `entry_count`, także przed zaksięgowaniem wpłaty. Ważność „X tygodni od pierwszego wejścia” liczona od daty pierwszych zajęć, na które się zapisała (dopóki żadnych — od dziś).
- **Wolne miejsce** = pojemność − potwierdzone − czekające na płatność. Zwolnione miejsce najpierw dostaje lista oczekujących (bez zmian).
- **Zwolnienie** zajęć odrabianych (zmiana 17.11): ≥1 h przed → odrobienie wraca i można je wykorzystać na inny termin do końca miesiąca; później → przepada (z ostrzeżeniem). Wejście z karnetu otwartego wraca przy zwolnieniu ≥1 h przed, później przepada (`late_release`).
- `reservations.kind`: `stala` | `odrobienie` | `otwarty`; na liście zajęć w panelu studia dopisek „odrabia” / „karnet otwarty”.
- Klientka: strona „Wolne miejsca” (`/panel/wolne-miejsca`), link z panelu i z „Moich zajęć”.

## Paczka 2 — przed zapisami na grudzień (17.11.2026)

- **Lista oczekujących na pojedyncze terminy** (decyzja Kamili): na „Wolnych miejscach” pełne zajęcia mają „Dopisz do listy”. Odrobienie/wejście zużywa się dopiero przy wskoczeniu; gdy klientce już ich brak — wypada z listy, miejsce dostaje kolejna osoba. Wypisanie z listy w „Moich zajęciach”. Przy zapisie na cały miesiąc pełnych zajęć nadal nie da się wybrać.
- **Maile** (tylko na prawdziwe adresy, błąd wysyłki nie blokuje akcji): zgłoszenie przyjęte (+ przelew, 3 dni), wpłata zaksięgowana (raz), wskoczyłaś z listy, zapisy otwarte — ten ostatni wysyła admin przyciskiem w harmonogramie, raz na miesiąc, do klientek z aktywnym kontem.
- **„Zapisz mnie na te same zajęcia”**: zajęcia z poprzedniego miesiąca dopasowane do nowego grafiku (ten sam dzień, godzina, rodzaj).
- Ekran zapisów: terminy „nie będę” schowane, dni bez zajęć ukryte, pasek ceny i „Zgłoś” na dole telefonu.
- Instrukcja `/jak-to-dziala` (zrzuty w `public/images/jak-to-dziala`, bez prawdziwych danych), link w zaproszeniu, na logowaniu, w panelu i w Pomocy.

## 27. Komunikaty od studia na stronie Start (wdrożone 22.12.2026)

Prośba Mai: zamiast postów na FB przy nagłych odwołaniach — krótki komunikat widoczny po zalogowaniu.

- **Odbiorcy: wszystkie klientki.** W tej wersji nie ma wyboru, komu komunikat się pokazuje (np. tylko zapisanym na dane zajęcia) — widzi go każda zalogowana klientka.
- **Jeden aktywny komunikat naraz.** Klientka widzi go na górze strony Start: tytuł (duża czcionka), treść, data. Krzyżyk zamyka go na stałe (zapamiętane na koncie, nie na urządzeniu). Linki w treści są klikalne.
- **Bez archiwum u klientki** — nie ma linku „Poprzednie wiadomości od studia” (decyzja Kamili 22.12).
- **Bez maili i powiadomień** — komunikat widać tylko w aplikacji.
- **Panel admina, zakładka „Komunikaty”:**
  - „Aktualny”: tytuł, treść, tło, „Pokazuj do” (opcjonalnie; puste = do zakończenia), status i liczba klientek, które zamknęły komunikat, podgląd.
  - Przyciski: „Zapisz poprawkę” (nie pokazuje się ponownie tym, które zamknęły), „Opublikuj jako nowy” (zobaczą wszystkie, poprzedni trafia do historii), „Zakończ” (znika u wszystkich, zostaje w historii).
  - „Historia”: wszystkie komunikaty (data publikacji, tło, treść, okres widoczności, stan), „Otwórz” i „Użyj ponownie” (wkleja do nowego komunikatu).
- **Wygląd:** zamiast wgrywania obrazków — kilka gotowych teł do wyboru (np. zwykłe, ważne/odwołanie, dobra wiadomość, świąteczne, elegancko), dobranych tak, żeby tekst był zawsze czytelny na telefonie. Obrazki — ewentualnie później (wymagałyby trwałego miejsca na pliki; aplikacja na Railway nie ma dysku).

## 28. Wejścia prezentowe (wdrożone 22.12.2026)

Prośba Mai 21.12: kilka darmowych wejść na wybrane zajęcia, z licznikiem. Ustalenia z Kamilą 22.12:

- **Majka** w harmonogramie (szczegóły dnia) klika „🎁 Prezenty” przy zajęciach i wpisuje liczbę (0 = wyłącz). Nie więcej niż wolnych miejsc; nie mniej niż już wzięto. Przy zajęciach widzi „🎁 wzięte/dane”, a na liście zapisanych dopisek „🎁 prezent”.
- **Kto może wziąć:** tylko klientka z **opłaconym** karnetem (stały, otwarty, bez limitu) na miesiąc tych zajęć; **najwyżej 1 prezent w miesiącu**. Nie na zajęcia, na które już jest zapisana. Kto nie może wziąć — nie widzi karty.
- **Klientka** widzi kartę „🎁 Prezent od studia” na Start i w „Wolnych miejscach” (zajęcia, „zostały N wejścia”, przycisk „Biorę”). Do rozpoczęcia zajęć; dostępne = min(pozostałe prezenty, wolne miejsca).
- **Zwolnienie:** ≥ 1 h przed — prezent wraca do puli (klientka może wziąć inny w tym miesiącu); później — przepada. Prezent nie daje „wolnego wejścia” na inne zajęcia.
- **Rozliczenie:** karnet „wejście jednorazowe” (typ dodatkowego treningu) za 0 zł z notatką „Wejście prezentowe 🎁” i automatycznie zaksięgowaną wpłatą 0 zł — nic nie wisi do zapłaty.
- **Bez automatycznych powiadomień** — jeśli Majka chce dać znać, publikuje komunikat (§27).
