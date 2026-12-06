-- Promaker Stock: table permissions for the app.
-- Supabase projects created after 30 May 2026 don't open new tables to the app automatically,
-- so without these lines every read and save fails (even after a correct login).
-- Run once: Supabase → SQL Editor → New query → paste → Run. Safe to run more than once.

grant usage on schema public to authenticated;
grant select on public.members to authenticated;
grant select, insert, update, delete on public.pallets to authenticated;
grant select, insert, update on public.meta to authenticated;
grant execute on function public.is_member() to authenticated;

-- Make the API notice the new permissions right away.
notify pgrst, 'reload schema';
