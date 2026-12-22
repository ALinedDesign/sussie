=== Sussie ===
Contributors: tracksies
Tags: security, alerts, notifications, users, monitoring
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sussie tells you when things look suss. They don't block or fix anything.

== Description ==

Some break-ins don't look like break-ins. A new account turns up with a name like pwnq7f3m2x. A customer who's now an admin. Someone changes who new sign-ups are made as. Each one is easy to miss, and by the time anything looks wrong on the front of the site, it has been going on for a while.

Sussie watches for the small things that come first, and emails you in plain words.

Each alert says what Sussie saw, why that's unusual, and what to check. "A Customer account saved a change to a doc it shouldn't be able to edit." Then: why customers can't normally do that, and where to look.

Sussie only notices and tells you. They don't block anyone, lock anything or change your site. You decide what happens next.

= What it watches =

* **Bursts of sign-ups.** Several accounts made from one address in a few minutes, or slowly across a day.
* **Throwaway-looking usernames.** New accounts with random-looking names, especially several that look alike.
* **New administrators and role changes.** Anyone given admin access, or a role that can change settings, edit other accounts or install plugins.
* **Settings flipped.** "Anyone can register" turned on, the default role for new accounts changed, the site address or admin email changed, or a role given more power.
* **A low-level account doing admin-type things.** A customer or subscriber account saving changes to pages, posts or other content, or installing, switching on or off, updating or deleting plugins and themes.
* **Code or packed objects in saved data.** Code, or a packed PHP object that can make a site run code when it's unpacked, saved into a post, profile, comment, review or setting. Sussie looks at each save as it happens, and once an hour they check new database rows for packed objects written straight in.

Sussie watches themself too. If their settings are changed, or they're switched off or deleted, they tell you, including the address that used to get the alerts.

= Two kinds of finding =

**Look now** findings are emailed straight away. If a lot happen at once, Sussie sends up to five an hour and rolls the rest into one note, so your inbox doesn't flood.

**Worth a look** findings wait for a daily summary at a time you choose.

All of them are listed at Tools > Sussie, where you can mark each one as checked. A small panel on the dashboard shows what's new. Every check has its own switch there, and so do the daily summary, the daily list of new accounts and that panel. They all start on, apart from the list of new accounts.

= Copy for an AI assistant =

Not sure whether something is actually suss? Each finding has a Copy for an AI assistant button. It puts the finding's details on your clipboard with a question ready to go, so you can paste it into whichever AI you use and talk it through.

Email addresses keep their domain and hide the name part, unless you tick Include full email addresses. Sussie sends nothing themself: you choose where it goes.

= Where the alerts go =

The first time you open Sussie, they ask whether to send alerts to your site's admin email. Nothing is emailed until you say yes. You can send them somewhere else, to more than one address, or lock the address in wp-config.php with `define( 'SUSSIE_ALERT_EMAIL', 'you@example.com' );` so it can't be changed from wp-admin.

= Your data =

Findings are kept for 90 days by default (you can choose between 7 and 3,650). Sussie works with WordPress's own export and erase tools for personal data. Deleting the plugin removes its tables and settings.

= Part of the Tracksies family =

Sussie is one of the Tracksies, a family of little WordPress helpers. Each one does one job, on your own site.

If Sussie looks familiar, you may have met Dobsie. Same helpful dude, different focus: Dobsie finds out which plugin is slowing your site down, in a panel small enough to actually read. Sussie and Dobsie are both free, here on wordpress.org, and always will be.

The rest of the family looks after WooCommerce stores and business sites: reviews and testimonials (Trustie), customers and orders (Tracksies HQ), packing and returns (Packsie), points and perks (Perkie), your numbers (Squizzie), site search (Fetchie), and support chat and tickets (Helpie). They live at [tracksies.com](https://tracksies.com/).

== Installation ==

1. Install and activate Sussie.
2. Go to Tools > Sussie and confirm where alerts should go.
3. Optional: choose a daily summary time, turn checks on or off, and choose where Sussie sits in the menu.

== Frequently Asked Questions ==

= Does Sussie block attacks? =

No. Sussie notices and tells you. If you don't recognise an address in a finding, block it in your firewall, wherever that lives for your site: a security plugin, your host or Cloudflare.

= My site is behind Cloudflare or a proxy. Will the IP addresses be right? =

Tools > Sussie > Settings has a setting for where visitors' IP addresses come from. If every finding shows the same address, change it to match your setup.

= Does Sussie send my data anywhere? =

No. Alerts go by your site's own email. The AI copy only goes where you paste it.

== Screenshots ==

1. Findings at Tools > Sussie, with Look now and Worth a look.
2. The dashboard panel.

== Changelog ==

= 1.0.1 =
* Saved code is only reported when it's new or has changed.
* Plugin updates that leave a simple "done" marker no longer raise a finding.
* Saving an alert address in Settings now confirms it.

= 1.0.0 =
* First release.
