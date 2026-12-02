=== CNWS Appointment Booking ===
Contributors: cnwebstyle
Tags: booking, appointment, reservation, calendar, salon
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Online appointment and reservation booking with a booking form, opening hours, capacity and email confirmations.

== Description ==

CNWS Appointment Booking lets your customers book a time on your website. Create your services, set your opening hours and add the booking form to a page. Customers choose a service, a free date and time, enter their contact details and get a confirmation by email. Each customer gets a card with their bookings and your notes. You get an email for every new booking.

It works for a single hairdresser, therapist or consultant, and for places that take several bookings at the same time, such as a restaurant with a number of tables.

= Features =

* Unlimited services, each with its own duration.
* Opening hours with several time ranges per day, dated periods for holidays and changed hours, and blocks for single days or hours.
* Free times calculated from the service duration and the start interval, so a time can never be double booked.
* Capacity: keep one booking at a time, or let several bookings share a time (for example 30 tables). A time closes when the capacity is used. Customers can enter the number of people.
* Booking form as a block (“Booking form”) and as the shortcode `[cnwsbooking_form]`. Both show the same form, with services grouped by category.
* Search bar for the front page or a sidebar as a block (“Booking search bar”) and as the shortcode `[cnwsbooking_search]`: service, date and Find a time, which opens the booking form at that service and date. Two layouts: `layout="bar"` and `layout="compact"` (service and button). It works without JavaScript.
* Customer cards without accounts: bookings with the same phone number and email are gathered on one card with the customer's history. The customer list is sorted A–Z and can be searched.
* Staff notes: a note on the card that is shown at every visit, and a note for each visit. Both are written in the calendar or on the card, and only the staff see them.
* Clear steps: service, date and time, contact details, confirmation. It works with the keyboard and screen readers.
* Confirmation emails to the customer and the business, and emails when a booking is moved or cancelled. The business can switch its own emails off.
* Email log: every booking email, also the ones the business switched off, can be read under Booking → Settings → Email log.
* Calendar in the admin where you can move or cancel a booking and mark it as settled with the amount for the service, an optional amount for products and the payment method (cash, card, MobilePay, invoice or other).
* Your two brand colours in the form. Every other design value is a CSS variable with a sensible default.
* Customers pay on arrival. No online payment and no account is needed.

The form loads its CSS and JavaScript only on pages that contain the block or the shortcode.

= For developers and add-ons =

CNWS Appointment Booking is built on a public module API (version 1.1). Add-ons can add their own services, extra steps such as choosing a staff member, extra fields, extra content in the emails and filters for the free times, and they can override the design tokens. They can also add steps before the service in the booking form, extra sections on the customer card and their own pages in the Booking menu. Paid add-ons from the same author, for example one with staff, rooms and competencies, use the same API.

== Installation ==

1. Install and activate the plugin under Plugins → Add New, or upload the `cnws-booking-system` folder to `/wp-content/plugins/`.
2. Go to Booking → Services and create your first service.
3. Go to Booking → Settings → Opening hours and set when customers can book.
4. Add the block “Booking form” or the shortcode `[cnwsbooking_form]` to a page.
5. Optionally choose your colours and the email for new bookings under Booking → Settings → Online booking form.

== Frequently Asked Questions ==

= Can two customers book the same time? =

No. When a customer confirms, the time is checked again and reserved in one step. If someone else took the time a moment earlier, the customer is asked to choose another time.

= Can a restaurant use it? =

Yes. Under Booking → Settings → Online booking form, set “Bookings at the same time” to your number of tables. Each booking takes one table, and the customer enters the number of people. A time closes when all tables are booked. Table plans and table assignment are not part of the free plugin.

= Can customers pay online? =

No. In this plugin customers pay on arrival. You can mark a booking as settled in the calendar.

= Where do the emails come from? =

The plugin sends the emails with WordPress' own mail function, so they use your site's mail setup. New bookings go to the email you enter under Settings, otherwise to the site administrator email. Under Settings you can switch off the emails to the business about new, moved or cancelled bookings; customers always get theirs. Every email is kept in the Email log for 180 days.

= Can I change the look? =

Choose your primary and accent colour under Settings. Themes and add-ons can change any other design value through the CSS variables on `.cnwsbooking-form`.

= Does the plugin contact external services? =

No. The plugin makes no remote requests and loads no external files. All assets are included in the plugin.

= What happens to my bookings if I delete the plugin? =

They stay. Deactivating or deleting the plugin does not remove bookings, services, opening hours, the email log or settings, so nothing is lost if you reinstall it. Customers' personal data can be exported or erased at any time with WordPress' Export Personal Data and Erase Personal Data tools.

= I need staff that customers can choose, or several rooms =

That is what the paid add-ons are for. They extend the same booking form, so you do not need a second form.

== Screenshots ==

1. The booking form: choose a service.
2. Free times for a date.
3. Confirmation before booking, with payment on arrival.
4. The calendar under Booking, with the day's bookings.
5. Booking details in the calendar: staff notes, move, cancel and “Mark as settled” with amount and payment method.
6. A customer card with the customer's bookings and the staff's notes.
7. Services under Booking → Services.
8. Opening hours; periods, exceptions and a month view are on the same screen.

== Privacy ==

When a customer books, the plugin stores the name, email address, phone number, the number of people, any message and the chosen service and time with the booking in your site's database. This is needed to carry out the booking. The data is not sent anywhere except in the confirmation emails to the customer and the business.

Each booking also belongs to a customer card with the same details, so the business can see a customer's history. The staff can write notes on a card and on each visit; only the staff see them.

Every booking email is kept in the plugin's email log (recipient, subject and text) for 180 days, so the business can see what was sent. Older entries are deleted automatically.

To protect the form against automated bookings, the plugin counts recent bookings per visitor for ten minutes. It stores only a one-way hash of the visitor's IP address in a temporary WordPress transient and never stores the address itself.

Site owners can export and erase a customer's bookings with WordPress' Export Personal Data and Erase Personal Data tools. The export contains the customer cards (with the staff's notes), the contact details, the message and other form answers, and the booking emails. Erasure anonymizes the customer card, removes its notes, anonymizes the contact, removes the message and form answers and the text of the booking emails, and keeps the booking and any settlement so the calendar and the accounts stay correct.

The plugin sets no cookies and uses no tracking or analytics.

== Changelog ==

= 0.7.0 =
* New name: CNWS Appointment Booking.
* Search bar as a block and a shortcode: service, date and Find a time. Without a booking page it opens the form under the bar on the same page.
* Settings are grouped by subject in a side menu, and the booking form settings are in cards: booking page, the codes for your website, emails to the business and colours.
* The simple calendar's name and capacity are set under Services.
* Settings → Data: choose whether deleting the plugin also deletes its data. Off by default.
* Booking form: tidier service categories and clearer buttons for the alternative ways on.
* An archived resource leaves the calendar unless it has bookings in the period.
* For add-on modules: more of the public API, such as several booking form providers, opening hours and calendars per module, a Help area, and calendars that a hotel plugin can show.

= 0.6.0 =
* Customer booking form as a block and a shortcode: service, date and time, contact details, confirmation.
* Own Booking menu with Calendar, Customers, Services and Settings.
* Built-in calendar with unlimited services, opening hours, periods, blocks and capacity.
* Customer cards: bookings with the same phone number and email gathered on one card, with staff notes on the card and for each visit.
* Company details (name, address, company registration number, phone, email, website) sign every booking email.
* Confirmation, change and cancellation emails to the customer and the business; the business emails can be switched off, and every email is kept in an email log.
* Calendar with move, cancel and “Mark as settled” with amount and payment method.
* Primary and accent colour settings and CSS design tokens.
* Public module API 1.1 with booking form providers, extra steps and fields, free-time filters, mail hooks and reservation values.
* Updates now come from WordPress.org; the plugin no longer contacts any other server.

= 0.5.0 =
* Free start times for a service on a day, tempo and start interval per resource, a general start interval per module, customer search with the usual practitioner, and blocks drawn clearly in the Calendar.

= 0.4.1 =
* Resources without their own plan follow the opening hours. Opening hours show who follows them, and a resource can return to the opening hours.

= 0.4.0 =
* Shared availability screens, several time ranges per day, dated periods, a month calendar and a Danish translation of these screens.

= 0.3.0 =
* Reservation contacts, links, resource buffers, start intervals per service and personal-data export and erasure.

= 0.2.0 =
* Reservation reschedule, host calendars and module commands in the Calendar drawer.

= 0.1.0 =
* The generic booking foundation and a read-only Calendar preview.

== Upgrade Notice ==

= 0.7.0 =
Adds the search bar and regroups the settings. Nothing to do after updating.

= 0.6.0 =
Adds the customer booking form, emails and the built-in calendar. From this version the plugin is updated from WordPress.org.
