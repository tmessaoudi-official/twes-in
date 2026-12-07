# Next release — what changes for those who never chose

A setting nobody chose follows its default, so a default changed in a release changes what every installation that
never chose does, at its update. Each such change is named here, the key in backquotes, with what it was and what it
becomes; `api/tests/Architecture/SettingDefaultsChangedTest.php` reds on one left out, and on a line naming a default
that did not change. At the release, these lines move to the release's notes and the test's register
(`setting-defaults.json`) is written again from what ships.

## Defaults changed

- `demo.enabled` on a shop's own computer (`APP_INSTALLATION=onprem`): was on, becomes off. A shop that never set it
  no longer offers « Essayer la démo » to whoever reaches it on its network; an operator switches it on again from the
  platform's « Démo » card. A server keeps it on. (S2.9)
