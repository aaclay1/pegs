# Pegs and Jokers Online

Live multiplayer Pegs and Jokers with your house rules. PHP + MySQL, same setup as Cross Crib.

- `index.html` – the game (lobby, board, cards)
- `api.php` – game API; `engine.php` – the rules and the computer players
- `config.php` – database connector (reads `config.local.php`, which is never committed)
- `schema.sql` – the one database table (`pegs_games`)

## How a game works
- Pick 2, 4, 6 or 8 players (2 players use 4 boards, on facing boards).
- Each seat is a **Person** or a **Computer**, so 1, 3, 5 or 7 people can play.
- Play as individuals (7 cards each) or teams (3 cards each): two teams sitting every other seat,
  or (for 6 and 8) partners straight across the table.
- Share the 5-letter game code; the cards are dealt when every person has joined.
- **Reset Game** starts a new game with the same players, and the dealer moves to the next seat.

## Hostinger setup (one time)
1. **Subdomain:** hPanel → Domains → Subdomains → create one, for example `pegs.claysites.com`.
2. **Code:** hPanel → your site → Advanced → **Git** → add `https://github.com/aaclay1/pegs`,
   branch `main`, into the subdomain's folder (the same way Cross Crib is deployed).
   Turn on auto-deploy if you want pushes to go live by themselves.
3. **Database:** you can reuse the Cross Crib database (the table name is different), or make a
   new one in hPanel → Databases → MySQL Databases. Then open **phpMyAdmin**, pick the database,
   and **Import** `schema.sql` (or paste it into the SQL tab). This is optional: the site
   makes the `pegs_games` table by itself the first time it runs.
4. **config.local.php:** in File Manager, in the subdomain's folder next to `config.php`, create
   `config.local.php` with your database details:
   ```php
   <?php
   define('DB_HOST', 'localhost');
   define('DB_NAME', 'your_db_name');
   define('DB_USER', 'your_db_user');
   define('DB_PASS', 'your_db_password');
   ```
   (Copying the one from the Cross Crib folder works if you reuse that database.)
5. Open the subdomain and create a game.

## Local testing
`php -S 127.0.0.1:8099` in this folder with a `config.local.php` that defines
`DB_DSN` (for example `sqlite:/tmp/pegs.sqlite`) and a `pegs_games` table.

## House rules as built
- Pegs travel clockwise. Leaving Start, a peg heads away from its own Home and goes all the way
  around; an 8 (or the back half of a 9) from near Start can put it right behind Home instead.
- You can't land on or pass your own color. Landing on an opponent sends it to its Start;
  landing on a partner sends that peg to the hole right outside its Home. A peg sitting outside
  its own Home can only be landed on by an opponent. Pegs in Home can never be touched.
- Home needs the exact count, and once a peg reaches its Home it must go in.
- A, J, Q, K and Joker bring a peg out (or move 1/11/12/13). 8 moves back 8. 7 can split forward
  between two pegs; 9 must split, one forward and one back. Joker: your or a partner's peg from
  Start or the track jumps onto any other peg on the track.
- In teams you can move any teammate's pegs, any time.
- If no card in your hand can move, you burn one. The 5th burned card counts as an out card,
  then the burn pile goes to your discard pile. Playing an out card to come out also clears it.
- When the draw pile runs out, everything but each player's last played card is reshuffled.

`php tests/rules_test.php` and `php tests/computer_games_test.php` check the rules and play
full computer-only games in every mode.
