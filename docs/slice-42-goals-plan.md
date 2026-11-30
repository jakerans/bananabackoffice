# Slice 42: goals by year, quarter and month

From the first walkthrough on production
([walkthrough-2026-11-23.md](walkthrough-2026-11-23.md)): goals by year,
quarter and month, each month set by itself, for seasonality. "Go ahead"
(decision 240). Built 2026-11-30 (decision 241).

## As built

- **Settings > Locations, Sales goal this month, Change** opens a Location's
  goals for a year: twelve months in four quarters, each month its own
  figure. Each quarter and the year show their sum as the months are typed.
  **The same every month** fills all twelve from one figure, to change from
  there. The arrows go to the year before and after.
- **Only what changed is written.** A month's goal stands until a later
  month's is set, as monthly targets always have (decision 183), so a year
  with nothing set yet opens on what carries into it. Changing one month
  leaves the months around it, and the year after, as they were. Nothing is
  changed in place; each change is in the Audit Log.
- **The Executive Board** keeps the month against its goal, on pace or
  behind, and adds **Sold this quarter** and **Sold this year**, each against
  the sum of its months' goals, for each Location and the company.
- The weekly scorecard's "Sold Revenue vs Plan" already reads the month's
  goal, so it follows.

## Not in this slice

- **Goals for each salesperson.** Goals are the Location's, as targets were.
  Say if each salesperson should have their own, and whether they see them
  on Sales > Performance.
- Goals for anything but sold revenue (leads, appointments, completed
  revenue).

## Code

`App\Actions\Locations\SetYearSalesGoals`,
`App\Models\LocationSalesTarget::forMonths`,
`App\Support\Performance\ExecutiveBoard`; tests in
`tests/Feature/Settings/SalesGoalsTest.php`.
