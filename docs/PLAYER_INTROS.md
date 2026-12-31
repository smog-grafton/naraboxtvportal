# Player intros

The website plays a short NaraBox intro before every film and episode. Choose and
schedule it in the admin panel: **Content Management → Player intros**.

- An intro **with dates** plays inside them. The one **without dates** plays the
  rest of the year and comes back by itself.
- When two dated intros overlap, the one that started last plays.
- Dates are in Kampala time.
- Switching all of them off turns intros off.
- Pick a ready-made intro, or upload an MP4 (up to 8 seconds, 1920×1080, H.264,
  fading to black in the last half second).

The migration adds two: "Happy New Year 2027", until the end of 10 January 2027,
and "NaraBox TV intro", without dates.

`GET /api/v1/bootstrap?platform=nextjs_web` carries them as `player_intros`, the
strongest claim first, with their dates. Other platforms don't get the field.
