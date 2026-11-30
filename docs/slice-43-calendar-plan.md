# Slice 43: the calendar

From the first walkthrough on production
([walkthrough-2026-11-23.md](walkthrough-2026-11-23.md)): a real calendar
view beside the list; a new salesperson is asked to connect their business
calendar. Calendars are Google's (decision 234). "Go ahead" (decision 240).

## Step 43a as built (2026-11-30, decision 243)

- **Sales > Calendar has List and Month.** Month shows the month as a
  calendar: each day with its appointments, at the time of the Location they
  are in, each opening its lead. The arrows go a month back or on; **This
  month** comes back. Today is marked.
- **Appointments that were run or were a no-show stay on their day,** greyed
  and said so, so the month reads as what happened as well as what is
  coming. Cancelled ones are not shown.
- **The same people see the same appointments as in the list:** a manager,
  everyone's at the Locations they manage, each with its salesperson; anyone
  else, their own.
- The list, and everything under it (to close out, to rebook, pending bids),
  is unchanged. On a phone the month scrolls sideways inside its own box.

## Step 43b, not built: connecting Google Calendar

What it would do, as product-architecture.md 5.4 already says: each
salesperson connects their Google business calendar; Backoffice puts their
appointments on it and reads when they are busy, so nobody is booked over
another commitment; a salesperson who has not connected is prompted to, as
they are for a close-out or a handoff.

**It cannot be built until Jacob sets up Google's side**, as QuickBooks
needed Intuit's (decision 223):

1. A Google Cloud project for Banana, with the Google Calendar API switched
   on and an OAuth consent screen. If Banana uses Google Workspace, set the
   app to **Internal**: then it needs no review by Google and only Banana's
   people can connect.
2. An OAuth client ("Web application") with a redirect address on
   production and one on staging; the exact addresses are given when 43b
   starts.
3. The client's ID and secret put in Forge's environment for each site, by
   Jacob, never in chat.

## Questions for Jacob (43b)

1. **Does every salesperson have a Banana Google Workspace account?** If
   some use personal Gmail, the app cannot be Internal and Google must
   review it, which takes weeks.
2. **What Backoffice may do on their calendar.** *Recommended:* add and
   update its own appointments, and read only free or busy, never what their
   other events are.
3. **A busy time on Google:** does it stop a booking, or only warn whoever
   is booking? *Recommended:* warn, with the choice to book anyway.
4. **Must a salesperson connect** before they can be booked? *Recommended:*
   no; they are prompted until they do, and managers see who has not.

## Code (43a)

`resources/views/pages/sales/⚡calendar.blade.php`; tests in
`tests/Feature/Appointments/AppointmentChangeScreensTest.php`.
