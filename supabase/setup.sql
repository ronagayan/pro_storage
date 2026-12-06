-- Promaker Stock: one-time Supabase setup.
-- Run the whole file once in Supabase → SQL Editor → New query → Run.
-- Then set the team code (last section of README):  select public.set_team_code('your-code');

create extension if not exists pgcrypto with schema extensions;

-- Who may use the app: one row per phone/browser that entered the right team code.
create table if not exists public.members (
  uid uuid primary key references auth.users (id) on delete cascade,
  name text not null check (char_length(name) between 1 and 40),
  joined_at timestamptz not null default now()
);

-- The team code, stored hashed. No policy on this table: nobody reads it from the app.
create table if not exists public.team_secret (
  id int primary key default 1 check (id = 1),
  code_hash text not null
);

-- One row per pallet; the app keeps the whole pallet as JSON.
create table if not exists public.pallets (
  id text primary key check (id ~ '^p_[a-z0-9]{6,40}$'),
  data jsonb not null,
  updated_at timestamptz not null default now(),
  updated_by uuid
);

-- App settings (brand list).
create table if not exists public.meta (
  id text primary key,
  data jsonb not null,
  updated_at timestamptz not null default now()
);

alter table public.members enable row level security;
alter table public.team_secret enable row level security;
alter table public.pallets enable row level security;
alter table public.meta enable row level security;

create or replace function public.is_member() returns boolean
language sql stable security definer set search_path = public as $$
  select exists (select 1 from public.members where uid = auth.uid());
$$;

drop policy if exists "members see members" on public.members;
create policy "members see members" on public.members for select to authenticated using (public.is_member());

drop policy if exists "members use pallets" on public.pallets;
create policy "members use pallets" on public.pallets for all to authenticated using (public.is_member()) with check (public.is_member());

drop policy if exists "members use meta" on public.meta;
create policy "members use meta" on public.meta for all to authenticated using (public.is_member()) with check (public.is_member());

-- Table permissions for the app. Supabase projects created after 30 May 2026 don't grant these automatically.
grant usage on schema public to authenticated;
grant select on public.members to authenticated;
grant select, insert, update, delete on public.pallets to authenticated;
grant select, insert, update on public.meta to authenticated;
grant execute on function public.is_member() to authenticated;
revoke all on public.team_secret from anon, authenticated;

-- Stamp who changed a pallet and when.
create or replace function public.stamp_pallet() returns trigger
language plpgsql as $$
begin
  new.updated_at := now();
  new.updated_by := auth.uid();
  return new;
end $$;
drop trigger if exists stamp_pallet on public.pallets;
create trigger stamp_pallet before insert or update on public.pallets for each row execute function public.stamp_pallet();

-- Called by the login screen: right code → this phone becomes a member.
create or replace function public.join_team(p_code text, p_name text) returns boolean
language plpgsql security definer set search_path = public, extensions as $$
declare h text;
begin
  if auth.uid() is null then return false; end if;
  select code_hash into h from public.team_secret where id = 1;
  if h is null or p_code is null or extensions.crypt(p_code, h) <> h then
    perform pg_sleep(1);  -- slows down guessing
    return false;
  end if;
  insert into public.members (uid, name) values (auth.uid(), left(btrim(coalesce(p_name, '')), 40))
  on conflict (uid) do update set name = excluded.name;
  return true;
end $$;
revoke all on function public.join_team(text, text) from public, anon;
grant execute on function public.join_team(text, text) to authenticated;

-- Set or change the team code. Only from the SQL Editor (not callable from the app).
create or replace function public.set_team_code(p_code text) returns void
language sql security definer set search_path = public, extensions as $$
  insert into public.team_secret (id, code_hash) values (1, extensions.crypt(p_code, extensions.gen_salt('bf')))
  on conflict (id) do update set code_hash = excluded.code_hash;
$$;
revoke all on function public.set_team_code(text) from public, anon, authenticated;

-- Live updates between phones.
do $$ begin
  begin alter publication supabase_realtime add table public.pallets; exception when duplicate_object then null; end;
  begin alter publication supabase_realtime add table public.meta; exception when duplicate_object then null; end;
end $$;

-- Photos and PDFs of packing lists: private bucket, members only.
insert into storage.buckets (id, name, public) values ('photos', 'photos', false) on conflict (id) do nothing;
drop policy if exists "members read photos" on storage.objects;
create policy "members read photos" on storage.objects for select to authenticated using (bucket_id = 'photos' and public.is_member());
drop policy if exists "members add photos" on storage.objects;
create policy "members add photos" on storage.objects for insert to authenticated with check (bucket_id = 'photos' and public.is_member());

notify pgrst, 'reload schema';
