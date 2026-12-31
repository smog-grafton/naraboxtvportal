# Player intros

The website plays a short NaraBox intro before every film and episode. Choose and
schedule it in the admin panel: **Content Management → Player intros**.

- An intro **with dates** plays inside them. The one **without dates** plays the
  rest of the year and comes back by itself.
- When two dated intros overlap, the one that started last plays.
- Dates are in Kampala time.
- Switching all of them off turns intros off. The switch is in the list too.
- **Plays before** keeps an intro to films or to episodes. The other kind gets the
  next intro in line.
- **How often one viewer sees it**: every time, once per visit (until they close
  the tab) or once a day. In between, the film starts straight away; no other
  intro steps in. The viewer's browser remembers it, so another device counts anew.
- **Preview** plays the video. Ready-made intros play from the website
  (`FRONTEND_URL`), so the website has to be live with them first.
- Pick a ready-made intro, or upload an MP4 (up to 8 seconds, 1920×1080, H.264,
  fading to black in the last half second).

The migrations add two: "Happy New Year 2027", until the end of 10 January 2027,
and "NaraBox TV intro", without dates.

`GET /api/v1/bootstrap?platform=nextjs_web` carries them as `player_intros`, the
strongest claim first, with their dates, `plays_before` and `frequency`. Other
platforms don't get the field.

A new ready-made intro needs its files in the website and an entry in both
`PlayerIntro::BUILT_IN` / `BUILT_IN_FILES` here and `BUILT_IN` in the website's
`lib/player/intro.ts`.
