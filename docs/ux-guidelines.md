# Fartura UX Architecture

This document defines the experience rules introduced by issue #94 and is the reference for subsequent discovery, recipe, community and personal-area work.

## Product flow

The primary loop is:

**Home → search or discovery → recipe → action → continue discovering**

Authenticated users additionally have a direct loop:

**Profile → favorites / collections / own recipes → recipe**

The interface should not create intermediate screens when the destination can be reached directly.

## Navigation

The global navigation exposes the public catalogue first and the user's personal space second.

- **Recetas** is the public discovery entry point.
- **Favoritos**, **Colecciones** and **Mi perfil** are authenticated personal-space destinations.
- **Mis recetas** is shown to editorial users.
- Administration is secondary to the public discovery flow.
- Search is present in the header and is also promoted on the homepage.

Navigation states use `aria-current`, visible focus and the same semantic controls on desktop and mobile.

## Search

Search is a cross-product action, not a separate page that users must discover first.

The global and homepage search forms:

- submit normally to the existing search route;
- request JSON suggestions while the user types at least two characters;
- show at most six suggestions;
- let the user select with pointer or keyboard;
- send Enter to the full result page when no suggestion is selected;
- close on Escape or outside click;
- expose combobox/listbox semantics and active-option state.

The existing server-side search contract remains the source of truth.

## Homepage

The homepage is a discovery surface, not an institutional landing page.

Its hierarchy is:

1. Search prominently.
2. Published recipe discovery.
3. Clear next actions: search again, save recipes or manage personal collections.
4. A direct route back into the catalogue.

Sections must always contain real public content or a useful empty state.

## Recipe page

The recipe is the action centre.

The header answers:

- What is this?
- Who created it?
- How long does it take?
- How many servings does it produce?
- How difficult is it?
- What can I do now?

Primary actions are grouped together: save, share and return to discovery.

The body prioritises ingredients and preparation. Reviews remain part of the recipe context rather than becoming a separate navigation destination.

The page always ends with another discovery action so consuming one recipe does not become a dead end.

## Personal space

The profile is a hub, not just an edit form.

Identity editing remains simple and separate from activity navigation. Existing capabilities are exposed from the profile without inventing unsupported account operations.

Favorites and collections provide direct return paths into the discovery loop.

## Cooking mode

The recipe can enter a focused cooking mode without changing the canonical recipe URL or server-side data.

- The current recipe remains the source of truth.
- Primary controls collapse to the minimum required for cooking.
- Ingredients and steps stay readable on mobile and desktop.
- Steps are keyboard-operable and expose their completion state.
- Progress is communicated with a live status region.
- The mode respects reduced-motion preferences.
- Leaving cooking mode returns to the same recipe context.

## UI states

Reusable patterns must define:

- loading;
- empty;
- error;
- success;
- disabled / forbidden;
- keyboard focus;
- active navigation.

A screen without useful content must explain why and provide a next action whenever one exists.

## Responsive and accessibility rules

- Touch targets remain at least 44px high.
- Search and navigation remain usable without hover.
- Visible focus is preserved.
- Heading hierarchy remains valid.
- Search controls use explicit labels and autocomplete semantics.
- Reduced motion is respected.
- Layouts must not introduce horizontal overflow at the tested mobile, tablet and desktop widths.

## Performance

The redesign is server-rendered and keeps the existing backend read models and SEO routes. Autocomplete is progressive enhancement over the current JSON search response; the application remains usable when JavaScript is unavailable.
