package inventory

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// The GUIDs of the contract's sample server (docs/contract/0.3.0.md).
const (
	guidExample  = "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f" // example.test, archived
	guidShop     = "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d" // shop.example.test, archived and frozen
	guidMailonly = "3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f" // mailonly.example.test, archived
	guidNohost   = "7d8e9f0a-1b2c-4d3e-8f4a-5b6c7d8e9f0a" // nohost.example.test, switched off by the administrator
	guidBroken   = "8e9f0a1b-2c3d-4e4f-9a5b-6c7d8e9f0a1b" // broken.example.test, live but Plesk could not report it
)

func contractInventory(t *testing.T) string {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "contract", "inventory.json"))
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

func loadOutput(t *testing.T, out string) (Inventory, error) {
	t.Helper()
	return Load(context.Background(), cmdCfg(testutil.FakeInventory(t, out)))
}

func mustLoadOutput(t *testing.T, out string) Inventory {
	t.Helper()
	inv, err := loadOutput(t, out)
	if err != nil {
		t.Fatal(err)
	}
	return inv
}

// archiveObj returns a valid archive object for example.test (whose mail
// domains are example.test and shop.example.test), with keys overridden;
// a nil value removes the key.
func archiveObj(over map[string]any) map[string]any {
	a := map[string]any{
		"mode": "copy", "age_days": 730, "keep_flagged": true, "interval_hours": 12, "destination": "", "single_copy_ack": false,
		"domains": []map[string]any{
			{"id": "17", "guid": guidExample, "name": "example.test", "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}},
		},
	}
	for k, v := range over {
		if v == nil {
			delete(a, k)
		} else {
			a[k] = v
		}
	}
	return a
}

// archived returns sub() with an archive object, an owner and a panel
// status, with the subscription's own keys overridden by over.
func archived(archive map[string]any, over map[string]any) string {
	o := map[string]any{"panel_status": "active", "owner": map[string]any{"id": "5", "login": "cust1", "type": "customer"}, "archive": archive}
	for k, v := range over {
		o[k] = v
	}
	return sub(o)
}

func output(subs string, rest string) string {
	return `{"version": 2, "subscriptions": ` + subs + rest + `}`
}

func TestContractInventoryFixtureLoads(t *testing.T) {
	inv := mustLoadOutput(t, contractInventory(t))
	if len(inv.Subscriptions) != 5 {
		t.Fatalf("%d subscriptions kept; skipped %+v", len(inv.Subscriptions), inv.Skipped)
	}
	for _, s := range inv.Subscriptions {
		if s.ArchiveInvalid != "" {
			t.Errorf("%s: %s", s.Name, s.ArchiveInvalid)
		}
		if s.PanelStatus != PanelActive || s.Owner == nil {
			t.Errorf("%s: panel_status %q owner %+v", s.Name, s.PanelStatus, s.Owner)
		}
	}
	ex, _ := inv.Find("example.test")
	if a := ex.Archive; a == nil || a.Mode != "copy" || a.AgeDays != 730 || !a.KeepFlagged || a.IntervalHours != 12 || !a.SingleCopyAck ||
		len(a.Domains) != 2 || a.Domains[1].State != "frozen" || strings.Join(a.Domains[1].FrozenBy, ",") != "api" {
		t.Errorf("archive of example.test: %+v", ex.Archive)
	}
	if ex.Retention == nil || ex.Retention.Last != 40 || ex.Owner.Login != "cust1" || ex.Owner.Type != "customer" || ex.Owner.ID != "5" {
		t.Errorf("example.test: retention %+v owner %+v", ex.Retention, ex.Owner)
	}
	mo, _ := inv.Find("mailonly.example.test")
	if len(mo.Features) != 0 || mo.Archive == nil || mo.Archive.Mode != "copy-delete" {
		t.Errorf("archive-only subscription: %+v", mo)
	}
	if nh, _ := inv.Find("nohost.example.test"); nh.Archive != nil {
		t.Errorf("archive null decoded as %+v", nh.Archive)
	}
	bad := inv.Invalid()
	if len(bad) != 1 || bad[0].Name != "broken.example.test" || bad[0].ID != "33" || strings.Join(bad[0].GUIDs.List(), ",") != guidBroken {
		t.Errorf("invalid entries: %+v", bad)
	}
	if len(inv.HoldsBlocked()) != 0 {
		t.Errorf("holds blocked by %+v", inv.HoldsBlocked())
	}
	if len(inv.DomainsOff) != 2 || inv.DomainsOffInvalid != "" || inv.DomainOffGUID("nohost.example.test") != guidNohost {
		t.Errorf("domains_off %+v %q", inv.DomainsOff, inv.DomainsOffInvalid)
	}
	for _, c := range []struct {
		guid          string
		listed, known bool
		offBy         string
	}{
		{guidExample, true, true, ""},
		{guidShop, true, true, ""},
		{guidMailonly, true, true, ""},
		{guidNohost, false, true, "admin"},
		{guidBroken, false, false, ""},
		{"9f0a1b2c-3d4e-4f5a-8b6c-7d8e9f0a1b2c", false, true, ""},
	} {
		listed, offBy, known := inv.LiveDomain(c.guid)
		if listed != c.listed || known != c.known || strings.Join(offBy, ",") != c.offBy {
			t.Errorf("LiveDomain(%s) = %v %q %v, want %v %q %v", c.guid, listed, offBy, known, c.listed, c.offBy, c.known)
		}
	}
	if s, d, ok := inv.ArchivedDomain(guidShop); !ok || s.Name != "example.test" || d.Name != "shop.example.test" {
		t.Errorf("ArchivedDomain(shop) = %s %+v %v", s.Name, d, ok)
	}
	if _, ok := inv.NamedBySkip(guidBroken); !ok {
		t.Error("NamedBySkip(broken) not found")
	}
	if _, ok := inv.NamedBySkip(guidExample); ok {
		t.Error("NamedBySkip(example) found")
	}
}

// Every rule of the archive object fails only the archive part of its
// subscription: the subscription stays in the inventory for its backups,
// nothing becomes an invalid entry, and the reason names the rule.
func TestInvalidArchiveFailsOnlyTheArchivePart(t *testing.T) {
	dom := func(over map[string]any) []map[string]any {
		d := map[string]any{"id": "17", "guid": guidExample, "name": "example.test", "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}}
		for k, v := range over {
			if v == nil {
				delete(d, k)
			} else {
				d[k] = v
			}
		}
		return []map[string]any{d}
	}
	many := make([]map[string]any, 1001)
	for i := range many {
		many[i] = dom(nil)[0]
	}
	frozenByPanel := dom(map[string]any{"state": "frozen", "frozen_by": []string{"panel"}})
	null := json.RawMessage("null")
	cases := map[string]struct {
		archive map[string]any
		over    map[string]any
		want    string
	}{
		"mode":                      {archiveObj(map[string]any{"mode": "move"}), nil, `mode: "move" must be copy or copy-delete`},
		"mode missing":              {archiveObj(map[string]any{"mode": nil}), nil, "mode: is required"},
		"age too low":               {archiveObj(map[string]any{"age_days": 29}), nil, "age_days: 29 must be 30-36500"},
		"age too high":              {archiveObj(map[string]any{"age_days": 36501}), nil, "age_days: 36501 must be 30-36500"},
		"age missing":               {archiveObj(map[string]any{"age_days": nil}), nil, "age_days: is required"},
		"interval":                  {archiveObj(map[string]any{"interval_hours": 8}), nil, "interval_hours: 8 must be 6, 12 or 24"},
		"keep_flagged missing":      {archiveObj(map[string]any{"keep_flagged": nil}), nil, "keep_flagged: is required"},
		"single_copy_ack missing":   {archiveObj(map[string]any{"single_copy_ack": nil}), nil, "single_copy_ack: is required"},
		"destination missing":       {archiveObj(map[string]any{"destination": nil}), nil, "destination: is required"},
		"destination unknown":       {archiveObj(map[string]any{"destination": "nope"}), nil, `destination: "nope" is not in destinations`},
		"client destination":        {archiveObj(map[string]any{"destination": "client:7"}), nil, `destination: "client:7": a client's own destination is not available in this version`},
		"no domains":                {archiveObj(map[string]any{"domains": []map[string]any{}}), nil, "domains: must list 1-1000 domains, got 0"},
		"domains missing":           {archiveObj(map[string]any{"domains": nil}), nil, "domains: must list 1-1000 domains, got 0"},
		"too many domains":          {archiveObj(map[string]any{"domains": many}), nil, "domains: must list 1-1000 domains, got 1001"},
		"domain id":                 {archiveObj(map[string]any{"domains": dom(map[string]any{"id": "017"})}), nil, `domains[0].id: "017" must be a panel id`},
		"domain guid upper case":    {archiveObj(map[string]any{"domains": dom(map[string]any{"guid": strings.ToUpper(guidExample)})}), nil, "domains[0].guid"},
		"domain guid short":         {archiveObj(map[string]any{"domains": dom(map[string]any{"guid": "6f1c2d3"})}), nil, "domains[0].guid"},
		"domain name not mail":      {archiveObj(map[string]any{"domains": dom(map[string]any{"name": "other.test"})}), nil, "domains[0].name: other.test is not one of this subscription's mail_domains"},
		"domain state":              {archiveObj(map[string]any{"domains": dom(map[string]any{"state": "held"})}), nil, `domains[0].state: "held" must be active or frozen`},
		"enabled_by empty":          {archiveObj(map[string]any{"domains": dom(map[string]any{"enabled_by": []string{}})}), nil, "domains[0].enabled_by: is empty"},
		"enabled_by missing":        {archiveObj(map[string]any{"domains": dom(map[string]any{"enabled_by": nil})}), nil, "domains[0].enabled_by: is empty"},
		"enabled_by unknown":        {archiveObj(map[string]any{"domains": dom(map[string]any{"enabled_by": []string{"client"}})}), nil, `domains[0].enabled_by: unknown source "client"`},
		"enabled_by twice":          {archiveObj(map[string]any{"domains": dom(map[string]any{"enabled_by": []string{"plan", "plan"}})}), nil, `domains[0].enabled_by: source "plan" listed twice`},
		"frozen without a reason":   {archiveObj(map[string]any{"domains": dom(map[string]any{"state": "frozen", "frozen_by": []string{}})}), nil, "domains[0].frozen_by: is empty but the state is frozen"},
		"frozen_by on active":       {archiveObj(map[string]any{"domains": dom(map[string]any{"frozen_by": []string{"admin"}})}), nil, "domains[0].frozen_by: is not empty but the state is active"},
		"frozen_by unknown":         {archiveObj(map[string]any{"domains": dom(map[string]any{"state": "frozen", "frozen_by": []string{"client"}})}), nil, `domains[0].frozen_by: unknown source "client"`},
		"panel freeze while active": {archiveObj(map[string]any{"domains": frozenByPanel}), nil, "domains[0].frozen_by: contains panel but panel_status is active"},
		"suspended without panel":   {archiveObj(map[string]any{"domains": dom(map[string]any{"state": "frozen", "frozen_by": []string{"admin"}})}), map[string]any{"panel_status": "suspended"}, "domains[0].frozen_by: lacks panel but panel_status is suspended"},
		"suspended and active":      {archiveObj(nil), map[string]any{"panel_status": "suspended"}, "domains[0].frozen_by: lacks panel but panel_status is suspended"},
		"guid twice":                {archiveObj(map[string]any{"domains": append(dom(nil), dom(map[string]any{"id": "23", "name": "shop.example.test"})...)}), nil, "domain GUID " + guidExample + " is listed twice"},
		"id twice":                  {archiveObj(map[string]any{"domains": append(dom(nil), dom(map[string]any{"guid": guidShop, "name": "shop.example.test"})...)}), nil, `domain id "17" is listed twice`},
		"name twice":                {archiveObj(map[string]any{"domains": append(dom(nil), dom(map[string]any{"id": "23", "guid": guidShop})...)}), nil, "domain example.test is listed twice"},
		"panel_status missing":      {archiveObj(nil), map[string]any{"panel_status": ""}, `panel_status: "" must be active or suspended`},
		"panel_status unknown":      {archiveObj(nil), map[string]any{"panel_status": "disabled"}, `panel_status: "disabled" must be active or suspended`},
		"owner missing":             {archiveObj(nil), map[string]any{"owner": nil}, "owner: is required"},
		"owner id":                  {archiveObj(nil), map[string]any{"owner": map[string]any{"id": "0", "login": "cust1", "type": "customer"}}, `owner.id: "0" must be a panel id`},
		"owner login":               {archiveObj(nil), map[string]any{"owner": map[string]any{"id": "5", "login": "-cust1", "type": "customer"}}, `owner.login: "-cust1"`},
		"owner type":                {archiveObj(nil), map[string]any{"owner": map[string]any{"id": "5", "login": "cust1", "type": "client"}}, `owner.type: "client" must be admin, reseller or customer`},
		// A null reads as the zero value, so it counts as missing: a null
		// keep_flagged would otherwise let flagged mail be removed.
		"mode null":            {archiveObj(map[string]any{"mode": null}), nil, "mode: is required"},
		"age null":             {archiveObj(map[string]any{"age_days": null}), nil, "age_days: is required"},
		"interval null":        {archiveObj(map[string]any{"interval_hours": null}), nil, "interval_hours: is required"},
		"keep_flagged null":    {archiveObj(map[string]any{"keep_flagged": null}), nil, "keep_flagged: is required"},
		"destination null":     {archiveObj(map[string]any{"destination": null}), nil, "destination: is required"},
		"single_copy_ack null": {archiveObj(map[string]any{"single_copy_ack": null}), nil, "single_copy_ack: is required"},
		"domains null":         {archiveObj(map[string]any{"domains": null}), nil, "domains: must list 1-1000 domains, got 0"},
		// A value of the wrong type is an adapter's bug in one object: it
		// fails that archive, never the backups of the whole server.
		"keep_flagged a string":   {archiveObj(map[string]any{"keep_flagged": "true"}), nil, "keep_flagged: has the wrong type (a JSON string where bool is expected)"},
		"age a string":            {archiveObj(map[string]any{"age_days": "730"}), nil, "age_days: has the wrong type (a JSON string where int is expected)"},
		"age a fraction":          {archiveObj(map[string]any{"age_days": 730.5}), nil, "age_days: has the wrong type"},
		"mode a number":           {archiveObj(map[string]any{"mode": 1}), nil, "mode: has the wrong type"},
		"domains an object":       {archiveObj(map[string]any{"domains": map[string]any{}}), nil, "domains: has the wrong type (a JSON object where"},
		"domain state a number":   {archiveObj(map[string]any{"domains": dom(map[string]any{"state": 5})}), nil, "domains[0].state: has the wrong type"},
		"domain enabled_by a str": {archiveObj(map[string]any{"domains": dom(map[string]any{"enabled_by": "plan"})}), nil, "domains[0].enabled_by: has the wrong type"},
		"domain not an object":    {archiveObj(map[string]any{"domains": []any{"example.test"}}), nil, "domains[0]: is not a JSON object"},
		"archive not an object":   {map[string]any{}, map[string]any{"archive": "copy"}, "archive: is not a JSON object"},
		"owner id a number":       {archiveObj(nil), map[string]any{"owner": map[string]any{"id": 5, "login": "cust1", "type": "customer"}}, "owner.id: has the wrong type (a JSON number where string is expected)"},
		"owner not an object":     {archiveObj(nil), map[string]any{"owner": "cust1"}, "owner: is not a JSON object"},
		"panel_status a number":   {archiveObj(nil), map[string]any{"panel_status": 1}, `panel_status: "1" must be active or suspended`},
		"panel_status a list":     {archiveObj(nil), map[string]any{"panel_status": []string{"active"}}, `panel_status: "[\"active\"]" must be active or suspended`},
	}
	for name, c := range cases {
		inv, err := loadOutput(t, output(list(archived(c.archive, c.over)), ""))
		if err != nil {
			t.Errorf("%s: the whole inventory failed: %v", name, err)
			continue
		}
		if len(inv.Subscriptions) != 1 || len(inv.Invalid()) != 0 {
			t.Errorf("%s: the backup part failed too: %+v", name, inv.Skipped)
			continue
		}
		got := inv.Subscriptions[0].ArchiveInvalid
		if !strings.HasPrefix(got, "archive settings invalid: ") || !strings.Contains(got, c.want) {
			t.Errorf("%s: ArchiveInvalid = %q, want it to contain %q", name, got, c.want)
		}
		if _, _, ok := inv.ArchivedDomain(guidExample); ok {
			t.Errorf("%s: an invalid archive's domain counts as archived", name)
		}
		if _, _, known := inv.LiveDomain(guidExample); known {
			t.Errorf("%s: the state of an invalid archive's GUID is known", name)
		}
	}
	// The valid cases next to them: every source, a panel freeze of a
	// suspended subscription, several domains.
	for name, c := range map[string]struct{ archive, over map[string]any }{
		"suspended":        {archiveObj(map[string]any{"domains": dom(map[string]any{"state": "frozen", "frozen_by": []string{"panel", "admin", "api"}})}), map[string]any{"panel_status": "suspended"}},
		"every source":     {archiveObj(map[string]any{"domains": dom(map[string]any{"enabled_by": []string{"plan", "admin", "api"}})}), nil},
		"copy-delete":      {archiveObj(map[string]any{"mode": "copy-delete", "age_days": 30, "interval_hours": 6}), nil},
		"other dest":       {archiveObj(map[string]any{"destination": "other", "age_days": 36500, "interval_hours": 24}), nil},
		"two domains":      {archiveObj(map[string]any{"domains": append(dom(nil), dom(map[string]any{"id": "23", "guid": guidShop, "name": "shop.example.test"})...)}), nil},
		"an administrator": {archiveObj(nil), map[string]any{"owner": map[string]any{"id": "1", "login": "admin", "type": "admin"}}},
		"a reseller":       {archiveObj(nil), map[string]any{"owner": map[string]any{"id": "4294967295", "login": "res.one@example.test", "type": "reseller"}}},
	} {
		inv, err := loadOutput(t, output(list(archived(c.archive, c.over)), ""))
		if err != nil || len(inv.Subscriptions) != 1 || inv.Subscriptions[0].ArchiveInvalid != "" {
			t.Errorf("%s refused: %v %+v", name, err, inv.Subscriptions)
		}
	}
}

// Unknown keys anywhere inside the archive object, the owner or a
// domains_off entry fail the whole inventory, as every other unknown key
// does: an adapter's typo fails loudly.
func TestUnknownKeyInsideArchiveFailsTheLoad(t *testing.T) {
	withDomain := archiveObj(nil)
	withDomain["domains"] = []map[string]any{{"id": "17", "guid": guidExample, "name": "example.test", "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}, "frozen": true}}
	for name, out := range map[string]string{
		"archive":         output(list(archived(archiveObj(map[string]any{"keep_flaged": true}), nil)), ""),
		"archive.domains": output(list(archived(withDomain, nil)), ""),
		"owner":           output(list(archived(archiveObj(nil), map[string]any{"owner": map[string]any{"id": "5", "login": "cust1", "type": "customer", "name": "x"}})), ""),
		"subscription":    output(list(archived(archiveObj(nil), map[string]any{"archive_invalid": "x"})), ""),
		"domains_off":     output("[]", `, "domains_off": [{"guid": "`+guidNohost+`", "off_by": [], "why": "x"}]`),
		// A value of the wrong type fails only its part (see the cases above
		// and TestDomainsOff), but never hides an unknown key next to it.
		"archive and a type":     output(list(archived(archiveObj(map[string]any{"age_days": "730", "keep_flaged": true}), nil)), ""),
		"domains_off and a type": output("[]", `, "domains_off": [{"guid": "`+guidNohost+`", "off_by": "admin", "why": "x"}]`),
	} {
		if _, err := loadOutput(t, out); err == nil || !strings.Contains(err.Error(), "inventory_command output") {
			t.Errorf("%s: %v", name, err)
		}
	}
}

// A GUID listed by two subscriptions' archives makes both archives
// invalid; their backups run, and a third archive is not touched.
func TestDuplicateGUIDMarksEveryArchiveInvalid(t *testing.T) {
	a := archived(archiveObj(nil), nil)
	b := archived(archiveObj(map[string]any{"domains": []map[string]any{
		{"id": "40", "guid": guidExample, "name": "second.example.test", "state": "active", "enabled_by": []string{"api"}, "frozen_by": []string{}}}}),
		map[string]any{"id": "40", "name": "second.example.test", "mail_domains": []string{"second.example.test"}, "databases": []map[string]string{}})
	c := archived(archiveObj(map[string]any{"domains": []map[string]any{
		{"id": "30", "guid": guidMailonly, "name": "mailonly.example.test", "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}}}}),
		map[string]any{"id": "30", "name": "mailonly.example.test", "mail_domains": []string{"mailonly.example.test"}, "databases": []map[string]string{}})
	inv := mustLoadOutput(t, output(list(a, b, c), `, "domains_off": []`))
	if len(inv.Subscriptions) != 3 || len(inv.Invalid()) != 0 {
		t.Fatalf("%+v %+v", inv.Subscriptions, inv.Skipped)
	}
	for _, name := range []string{"example.test", "second.example.test"} {
		s, _ := inv.Find(name)
		if !strings.Contains(s.ArchiveInvalid, "domain GUID "+guidExample+" is also listed by") {
			t.Errorf("%s: %q", name, s.ArchiveInvalid)
		}
	}
	if s, _ := inv.Find("mailonly.example.test"); s.ArchiveInvalid != "" {
		t.Errorf("unrelated archive: %q", s.ArchiveInvalid)
	}
	if listed, _, known := inv.LiveDomain(guidExample); !listed || known {
		t.Errorf("a GUID listed twice: listed %v known %v", listed, known)
	}
	if listed, _, known := inv.LiveDomain(guidMailonly); !listed || !known {
		t.Errorf("the unrelated archive's GUID: listed %v known %v", listed, known)
	}
	// The same domain id in two archives (two GUIDs) is a duplicate too.
	b = archived(archiveObj(map[string]any{"domains": []map[string]any{
		{"id": "17", "guid": guidShop, "name": "second.example.test", "state": "active", "enabled_by": []string{"api"}, "frozen_by": []string{}}}}),
		map[string]any{"id": "40", "name": "second.example.test", "mail_domains": []string{"second.example.test"}, "databases": []map[string]string{}})
	inv = mustLoadOutput(t, output(list(a, b), ""))
	for _, s := range inv.Subscriptions {
		if !strings.Contains(s.ArchiveInvalid, `domain id "17" is also listed by`) {
			t.Errorf("%s: %q", s.Name, s.ArchiveInvalid)
		}
	}
}

// Skip entries carry the subscription id and the domain GUIDs the adapter
// knows. They stay lenient: a malformed id or guids never fails the
// inventory, but the entry then counts as a failure whose domains are
// unknown, which blocks every hold (ruling 5 of the 0.2.1 delta).
func TestSkipEntriesWithIDAndGUIDs(t *testing.T) {
	out := `{"version": 2, "subscriptions": [], "skipped": [` +
		`{"name": "broken.example.test", "reason": "Plesk could not report it", "invalid": true, "id": "33", "guids": ["` + guidBroken + `"]},` +
		`{"name": "nomail.example.test", "reason": "archiving is on but the domain has no mail service", "id": "35", "guids": ["` + guidNohost + `", "` + guidNohost + `"]},` +
		`{"name": "odd.example.test", "reason": "x", "guids": "` + guidExample + `"},` +
		`{"name": "upper.example.test", "reason": "y", "guids": ["` + strings.ToUpper(guidShop) + `"]},` +
		`{"name": "badid.example.test", "reason": "z", "id": 36},` +
		`{"name": "noid.example.test", "reason": "left out: the panel did not answer", "invalid": true, "id": "37"},` +
		`{"name": "note.example.test", "reason": "no web hosting"}]}`
	inv := mustLoadOutput(t, out)
	want := []Skip{
		{Name: "broken.example.test", Reason: "Plesk could not report it", Invalid: true, ID: "33", GUIDs: GUIDList(guidBroken)},
		{Name: "nomail.example.test", Reason: "archiving is on but the domain has no mail service", ID: "35", GUIDs: GUIDList(guidNohost)},
		{Name: "odd.example.test", Reason: "x; " + skipGUIDsUnread, Invalid: true, identity: identityPartial},
		{Name: "upper.example.test", Reason: "y; " + skipGUIDsUnread, Invalid: true, identity: identityPartial},
		{Name: "badid.example.test", Reason: "z; " + skipIDUnread, Invalid: true, identity: identityPartial},
		{Name: "noid.example.test", Reason: "left out: the panel did not answer", Invalid: true, ID: "37"},
		{Name: "note.example.test", Reason: "no web hosting"},
	}
	if len(inv.Skipped) != len(want) {
		t.Fatalf("%+v", inv.Skipped)
	}
	for i := range want {
		if inv.Skipped[i] != want[i] {
			t.Errorf("skipped[%d] = %+v, want %+v", i, inv.Skipped[i], want[i])
		}
	}
	var blocked []string
	for _, s := range inv.HoldsBlocked() {
		blocked = append(blocked, s.Name)
	}
	if strings.Join(blocked, " ") != "odd.example.test upper.example.test badid.example.test noid.example.test" {
		t.Errorf("HoldsBlocked = %q", blocked)
	}
	if s, ok := inv.NamedBySkip(guidNohost); !ok || s.Name != "nomail.example.test" {
		t.Errorf("NamedBySkip(nohost) = %+v %v", s, ok)
	}
	// Printed, an entry carries its id and guids as a list; one without
	// them prints as in 0.2.1.
	b, _ := json.Marshal(inv.Skipped[:2])
	if string(b) != `[{"name":"broken.example.test","reason":"Plesk could not report it","invalid":true,"id":"33","guids":["`+guidBroken+`"]},`+
		`{"name":"nomail.example.test","reason":"archiving is on but the domain has no mail service","id":"35","guids":["`+guidNohost+`"]}]` {
		t.Errorf("%s", b)
	}
	b, _ = json.Marshal(inv.Skipped[6])
	if string(b) != `{"name":"note.example.test","reason":"no web hosting"}` {
		t.Errorf("%s", b)
	}
	// An invalid entry for part of a listed subscription (its website
	// files), by name or by id, blocks nothing: the subscription's archive
	// object says which of its domains are archived.
	listed := list(archived(archiveObj(nil), nil))
	for _, entry := range []string{
		`{"name": "example.test", "reason": "website files: not backed up", "invalid": true}`,
		`{"name": "renamed.example.test", "reason": "website files: not backed up", "invalid": true, "id": "17"}`,
		`{"name": "example.test", "reason": "website files: not backed up", "invalid": true, "id": "17", "guids": ["` + guidExample + `"]}`,
	} {
		inv = mustLoadOutput(t, output(listed, `, "skipped": [`+entry+`]`))
		if len(inv.Invalid()) != 1 || len(inv.HoldsBlocked()) != 0 {
			t.Errorf("%s: invalid %+v, blocked %+v", entry, inv.Invalid(), inv.HoldsBlocked())
		}
		if _, _, ok := inv.ArchivedDomain(guidExample); !ok {
			t.Errorf("%s: the listed archive is not archived", entry)
		}
		if listed, _, known := inv.LiveDomain(guidExample); !listed || !known {
			t.Errorf("%s: LiveDomain = listed %v known %v", entry, listed, known)
		}
	}
	// An entry whose id or guids could not be read does not say which
	// domains it is about, even when its name or id matches a listed
	// subscription: an adapter's line for a dropped domain of that
	// subscription carries its id, and the dropped domain is in no archive
	// object. It blocks every hold, and LiveDomain knows no domain outside
	// the archives (ruling 5).
	for _, entry := range []string{
		`{"name": "shop.example.test", "reason": "dropped", "id": "17", "guids": ["` + strings.ToUpper(guidShop) + `"]}`,
		`{"name": "example.test", "reason": "dropped", "guids": "` + guidShop + `"}`,
		`{"name": "example.test", "reason": "dropped", "id": 17, "guids": ["` + guidShop + `"]}`,
	} {
		inv = mustLoadOutput(t, output(listed, `, "skipped": [`+entry+`], "domains_off": []`))
		if len(inv.HoldsBlocked()) != 1 {
			t.Errorf("%s: HoldsBlocked = %+v", entry, inv.HoldsBlocked())
		}
		if listed, _, known := inv.LiveDomain(guidShop); listed || known {
			t.Errorf("%s: LiveDomain(shop) = listed %v known %v", entry, listed, known)
		}
		if listed, _, known := inv.LiveDomain(guidExample); !listed || !known {
			t.Errorf("%s: LiveDomain(example) = listed %v known %v", entry, listed, known)
		}
	}
	// While a webspace could not be read at all, any domain outside the
	// archives may be one of its own, so none is known not to be live; the
	// archives that were read still answer.
	inv = mustLoadOutput(t, output(listed, `, "skipped": [{"name": "unread.example.test", "reason": "the panel did not answer", "invalid": true, "id": "50"}], "domains_off": []`))
	if len(inv.HoldsBlocked()) != 1 {
		t.Errorf("HoldsBlocked = %+v", inv.HoldsBlocked())
	}
	if listed, _, known := inv.LiveDomain(guidNohost); listed || known {
		t.Errorf("unread webspace: LiveDomain(nohost) = listed %v known %v", listed, known)
	}
	if listed, _, known := inv.LiveDomain(guidExample); !listed || !known {
		t.Errorf("unread webspace: LiveDomain(example) = listed %v known %v", listed, known)
	}
	// An invalid entry with GUIDs blocks only its own domains.
	inv = mustLoadOutput(t, `{"version": 2, "subscriptions": [], "skipped": [{"name": "b.example.test", "reason": "r", "invalid": true, "guids": ["`+guidBroken+`"]}]}`)
	if len(inv.HoldsBlocked()) != 0 {
		t.Errorf("%+v", inv.HoldsBlocked())
	}
}

// An invalid archive object of a listed subscription that does not give
// a readable, valid GUID for every domain does not say which domains it
// is about: like an invalid entry without identity, it blocks every hold,
// and no domain outside the valid archives is known not to be live, so
// purge refuses. An invalid object whose GUIDs are all readable blocks
// only its own GUIDs.
func TestAnUnreadableArchiveObjectBlocksEveryHold(t *testing.T) {
	second := map[string]any{"id": "23", "guid": 23, "name": "shop.example.test", "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}}
	first := archiveObj(nil)["domains"].([]map[string]any)[0]
	upper := map[string]any{}
	for k, v := range first {
		upper[k] = v
	}
	upper["guid"] = strings.ToUpper(guidExample)
	for name, s := range map[string]string{
		"domains an object":     archived(archiveObj(map[string]any{"domains": map[string]any{}}), nil),
		"domains missing":       archived(archiveObj(map[string]any{"domains": nil}), nil),
		"domains empty":         archived(archiveObj(map[string]any{"domains": []any{}}), nil),
		"domain guid a number":  archived(archiveObj(map[string]any{"domains": []map[string]any{first, second}}), nil),
		"domain not an object":  archived(archiveObj(map[string]any{"domains": []any{first, "shop.example.test"}}), nil),
		"guid in upper case":    archived(archiveObj(map[string]any{"domains": []map[string]any{upper}}), nil),
		"archive not an object": archived(nil, map[string]any{"archive": "x"}),
	} {
		inv := mustLoadOutput(t, output(list(s), `, "domains_off": []`))
		if len(inv.Subscriptions) != 1 || inv.Subscriptions[0].ArchiveInvalid == "" || len(inv.Invalid()) != 0 {
			t.Errorf("%s: %+v %+v", name, inv.Subscriptions, inv.Skipped)
			continue
		}
		if b := inv.HoldsBlocked(); len(b) != 1 || b[0].Name != "example.test" || b[0].ID != "17" || !strings.Contains(b[0].Reason, "archive settings invalid") {
			t.Errorf("%s: HoldsBlocked = %+v", name, b)
		}
		if !inv.Subscriptions[0].ArchiveDomainsUnknown() {
			t.Errorf("%s: the domains are known", name)
		}
		for _, g := range []string{guidExample, guidShop, guidNohost} {
			if _, _, known := inv.LiveDomain(g); known {
				t.Errorf("%s: LiveDomain(%s) is known", name, g)
			}
		}
	}
	// Readable GUIDs: only they are unknown.
	inv := mustLoadOutput(t, output(list(archived(archiveObj(map[string]any{"mode": "bogus"}), nil)), `, "domains_off": []`))
	if len(inv.HoldsBlocked()) != 0 || inv.Subscriptions[0].ArchiveDomainsUnknown() {
		t.Errorf("readable GUIDs: %+v", inv.HoldsBlocked())
	}
	if _, _, known := inv.LiveDomain(guidExample); known {
		t.Error("readable GUIDs: the invalid archive's GUID is known")
	}
	if listed, _, known := inv.LiveDomain(guidNohost); listed || !known {
		t.Errorf("readable GUIDs: LiveDomain(nohost) = listed %v known %v", listed, known)
	}
}

// A subscription the core refuses keeps, in its invalid entry, its id and
// the GUIDs its archive object named, so none of those domains is held,
// removed or purged while the entry is invalid; one without an archive
// names no archived domain and blocks nothing; one whose archive GUIDs
// cannot be read blocks every hold.
func TestRefusedSubscriptionKeepsItsArchiveGUIDs(t *testing.T) {
	refused := map[string]any{"databases": []map[string]string{{"type": "mysql", "name": "mysql"}}}
	inv := mustLoadOutput(t, output(list(archived(archiveObj(nil), refused)), `, "domains_off": []`))
	bad := inv.Invalid()
	if len(inv.Subscriptions) != 0 || len(bad) != 1 || bad[0].ID != "17" || bad[0].GUIDs.List()[0] != guidExample {
		t.Fatalf("%+v", inv.Skipped)
	}
	if len(inv.HoldsBlocked()) != 0 {
		t.Errorf("%+v", inv.HoldsBlocked())
	}
	if listed, _, known := inv.LiveDomain(guidExample); listed || known {
		t.Errorf("LiveDomain = listed %v known %v", listed, known)
	}
	inv = mustLoadOutput(t, output(list(sub(refused)), ""))
	if b := inv.Invalid(); len(b) != 1 || b[0].ID != "17" || b[0].GUIDs != "" || len(inv.HoldsBlocked()) != 0 {
		t.Errorf("%+v %+v", b, inv.HoldsBlocked())
	}
	upper := archiveObj(map[string]any{"domains": []map[string]any{
		{"id": "17", "guid": strings.ToUpper(guidExample), "name": "example.test", "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}}}})
	inv = mustLoadOutput(t, output(list(archived(upper, refused)), ""))
	if len(inv.HoldsBlocked()) != 1 {
		t.Errorf("%+v", inv.Skipped)
	}
}

// An archive-only subscription (features []) needs no webspace, and its
// archive object is validated like any other; values that are set are
// still checked (0.2.1's rule, not 0.2.0's webspace requirement).
func TestArchiveOnlySubscription(t *testing.T) {
	only := map[string]any{"id": "30", "name": "mailonly.example.test", "features": []string{}, "sys_user": "", "uid": 0, "gid": 0, "home": "",
		"files": []string{}, "databases": []map[string]string{}, "mail_domains": []string{"mailonly.example.test"}}
	a := archiveObj(map[string]any{"mode": "copy-delete", "domains": []map[string]any{
		{"id": "30", "guid": guidMailonly, "name": "mailonly.example.test", "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}}}})
	inv := mustLoadOutput(t, output(list(archived(a, only)), ""))
	if len(inv.Subscriptions) != 1 || inv.Subscriptions[0].ArchiveInvalid != "" || len(inv.Subscriptions[0].Features) != 0 {
		t.Fatalf("%+v %+v", inv.Subscriptions, inv.Skipped)
	}
	for k, v := range map[string]any{"sys_user": "Bad User", "uid": -1, "home": "/etc"} {
		o := map[string]any{}
		for kk, vv := range only {
			o[kk] = vv
		}
		o[k] = v
		if inv := mustLoadOutput(t, output(list(archived(a, o)), "")); len(inv.Invalid()) != 1 {
			t.Errorf("archive-only with %s=%v accepted", k, v)
		}
	}
	// An archive needs the subscription's id, which its owner file records.
	o := map[string]any{"id": ""}
	for k, v := range only {
		if k != "id" {
			o[k] = v
		}
	}
	inv, err := Load(context.Background(), cfgWith(list(archived(a, o))))
	if err != nil || len(inv.Subscriptions) != 1 || !strings.Contains(inv.Subscriptions[0].ArchiveInvalid, "id: is required for archiving") {
		t.Errorf("%+v %v", inv.Subscriptions, err)
	}
}

// domains_off: each entry's rules, and what LiveDomain answers for purge.
func TestDomainsOff(t *testing.T) {
	ex := list(archived(archiveObj(nil), nil))
	off := func(entries string) string { return output(ex, `, "domains_off": [`+entries+`]`) }
	e := func(guid, offBy string) string { return `{"guid": "` + guid + `", "off_by": ` + offBy + `}` }

	// Without the key nothing outside the archives is known.
	inv := mustLoadOutput(t, output(ex, ""))
	if inv.DomainsOff != nil {
		t.Errorf("%+v", inv.DomainsOff)
	}
	if listed, _, known := inv.LiveDomain(guidNohost); listed || known {
		t.Errorf("no domains_off: listed %v known %v", listed, known)
	}
	if listed, _, known := inv.LiveDomain(guidExample); !listed || !known {
		t.Errorf("no domains_off, archived: listed %v known %v", listed, known)
	}
	// An empty list is a full answer: nothing else is live.
	inv = mustLoadOutput(t, off(""))
	if inv.DomainsOff == nil {
		t.Error("[] decoded as absent")
	}
	if listed, _, known := inv.LiveDomain(guidNohost); listed || !known {
		t.Errorf("empty domains_off: listed %v known %v", listed, known)
	}
	b, _ := json.Marshal(inv)
	if !strings.Contains(string(b), `"domains_off":[]`) {
		t.Errorf("%s", b)
	}

	inv = mustLoadOutput(t, off(e(guidNohost, `["admin", "client"]`)+","+e(guidMailonly, `[]`)))
	if _, offBy, known := inv.LiveDomain(guidNohost); !known || strings.Join(offBy, ",") != "admin,client" {
		t.Errorf("off by admin and client: %q %v", offBy, known)
	}
	if listed, offBy, known := inv.LiveDomain(guidMailonly); listed || !known || offBy == nil || len(offBy) != 0 {
		t.Errorf("off by nobody: listed %v %q %v", listed, offBy, known)
	}

	// A GUID twice, or with a bad off_by, is live with its state unknown;
	// the other entries keep their answer.
	for name, entries := range map[string]string{
		"twice":          e(guidNohost, `["admin"]`) + "," + e(guidNohost, `[]`),
		"unknown source": e(guidNohost, `["plan"]`),
		"source twice":   e(guidNohost, `["api", "api"]`),
		"no off_by":      `{"guid": "` + guidNohost + `"}`,
		"null off_by":    e(guidNohost, `null`),
	} {
		inv = mustLoadOutput(t, off(entries+","+e(guidMailonly, `["api"]`)))
		if listed, _, known := inv.LiveDomain(guidNohost); listed || known {
			t.Errorf("%s: listed %v known %v", name, listed, known)
		}
		if _, offBy, known := inv.LiveDomain(guidMailonly); !known || strings.Join(offBy, ",") != "api" {
			t.Errorf("%s: the other entry: %q %v", name, offBy, known)
		}
		if s, _ := inv.Find("example.test"); s.ArchiveInvalid != "" || len(inv.Invalid()) != 0 {
			t.Errorf("%s: %q %+v", name, s.ArchiveInvalid, inv.Skipped)
		}
	}

	// The name of an entry gives a restore the GUID of a domain whose
	// archiving is off: one entry of that name, never an entry whose name
	// is not a domain name (which leaves the GUIDs to purge), never a
	// name two GUIDs carry.
	n := func(guid, name string) string { return `{"guid": "` + guid + `", "name": ` + name + `, "off_by": []}` }
	inv = mustLoadOutput(t, off(n(guidNohost, `"nohost.example.test"`)+","+n(guidMailonly, `"bad name!"`)))
	if g := inv.DomainOffGUID("NoHost.example.test"); g != guidNohost {
		t.Errorf("by name: %q", g)
	}
	if g := inv.DomainOffGUID("bad name!"); g != "" || inv.DomainsOffInvalid != "" {
		t.Errorf("a name that is not a domain name: %q %q", g, inv.DomainsOffInvalid)
	}
	if _, _, known := inv.LiveDomain(guidMailonly); !known {
		t.Error("an entry with a bad name no longer answers purge")
	}
	if g := inv.DomainOffGUID("other.example.test"); g != "" {
		t.Errorf("an unlisted name: %q", g)
	}
	inv = mustLoadOutput(t, off(n(guidNohost, `"nohost.example.test"`)+","+n(guidMailonly, `"nohost.example.test"`)))
	if g := inv.DomainOffGUID("nohost.example.test"); g != "" {
		t.Errorf("a name of two GUIDs: %q", g)
	}
	inv = mustLoadOutput(t, off(n(guidNohost, `7`)+","+e(guidMailonly, `[]`)))
	if g := inv.DomainOffGUID("nohost.example.test"); g != "" || !strings.Contains(inv.DomainsOffInvalid, "domains_off[0].name") {
		t.Errorf("a name of the wrong type: %q %q", g, inv.DomainsOffInvalid)
	}

	// A GUID both off and archived makes that archive invalid.
	inv = mustLoadOutput(t, off(e(guidExample, `["admin"]`)))
	if s, _ := inv.Find("example.test"); !strings.Contains(s.ArchiveInvalid, "domain GUID "+guidExample+" is also in domains_off") {
		t.Errorf("%q", s.ArchiveInvalid)
	}
	if listed, _, known := inv.LiveDomain(guidExample); !listed || known {
		t.Errorf("archived and off: listed %v known %v", listed, known)
	}

	// A GUID that breaks the rule cannot say which domain it means, so the
	// list answers nothing; the inventory and its archives still load.
	inv = mustLoadOutput(t, off(e(strings.ToUpper(guidNohost), `["admin"]`)+","+e(guidMailonly, `["api"]`)))
	if !strings.Contains(inv.DomainsOffInvalid, "domains_off[0].guid") {
		t.Errorf("DomainsOffInvalid = %q", inv.DomainsOffInvalid)
	}
	if _, _, known := inv.LiveDomain(guidMailonly); known {
		t.Error("a broken domains_off still answers")
	}
	if s, _ := inv.Find("example.test"); s.ArchiveInvalid != "" {
		t.Errorf("%q", s.ArchiveInvalid)
	}

	// A value of the wrong type in domains_off fails only the list: it
	// answers nothing, and the inventory, its archives and backups load.
	for name, entries := range map[string]string{
		"off_by a string": e(guidNohost, `"admin"`) + "," + e(guidMailonly, `["api"]`),
		"guid a number":   `{"guid": 7, "off_by": []},` + e(guidMailonly, `["api"]`),
		"not an object":   `"` + guidNohost + `",` + e(guidMailonly, `["api"]`),
	} {
		inv, err := loadOutput(t, off(entries))
		if err != nil {
			t.Errorf("%s: the whole inventory failed: %v", name, err)
			continue
		}
		if !strings.HasPrefix(inv.DomainsOffInvalid, "domains_off cannot be used: domains_off[0]") {
			t.Errorf("%s: DomainsOffInvalid = %q", name, inv.DomainsOffInvalid)
		}
		if _, _, known := inv.LiveDomain(guidMailonly); known {
			t.Errorf("%s: a broken domains_off still answers", name)
		}
		if s, _ := inv.Find("example.test"); s.ArchiveInvalid != "" || len(inv.Invalid()) != 0 {
			t.Errorf("%s: %q %+v", name, s.ArchiveInvalid, inv.Skipped)
		}
	}
	inv, err := loadOutput(t, output(ex, `, "domains_off": {}`))
	if err != nil || !strings.Contains(inv.DomainsOffInvalid, "domains_off: has the wrong type") {
		t.Errorf("domains_off an object: %v %q", err, inv.DomainsOffInvalid)
	} else if _, _, known := inv.LiveDomain(guidNohost); known {
		t.Error("domains_off an object still answers")
	}

	// A domain a skip entry names is live with its state unknown, even when
	// domains_off lists it.
	inv = mustLoadOutput(t, output(ex, `, "skipped": [{"name": "nomail.example.test", "reason": "no mail service", "guids": ["`+guidNohost+`"]}], "domains_off": [`+e(guidNohost, `["admin"]`)+`]`))
	if listed, _, known := inv.LiveDomain(guidNohost); listed || known {
		t.Errorf("named by a skip entry: listed %v known %v", listed, known)
	}
}

// retention.last is part of a subscription's retention override.
func TestRetentionLast(t *testing.T) {
	inv, err := load(context.Background(), cfgWith(list(sub(map[string]any{"retention": map[string]int{"daily": 0, "weekly": 0, "monthly": 0, "last": 40}}))))
	if err != nil || inv.Subscriptions[0].Retention.Last != 40 {
		t.Fatalf("%+v %v", inv, err)
	}
	for _, last := range []int{-1, 10001} {
		if _, err := load(context.Background(), cfgWith(list(sub(map[string]any{"retention": map[string]int{"daily": 1, "last": last}})))); err == nil || !strings.Contains(err.Error(), "retention") {
			t.Errorf("last %d: %v", last, err)
		}
	}
}

// What the Plesk extension emits when Plesk gives no usable GUID for the
// main domain of a listed subscription (InventoryArchiveTest pins the
// same file as its build). The main domain's name is the subscription's,
// so the line names no subscription: it must block every hold, and the
// main domain's existing archive must not be concluded absent and held.
func TestAMainDomainWithoutAUsableGUIDBlocksEveryHold(t *testing.T) {
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "inventory-unusable-main-guid.json"))
	if err != nil {
		t.Fatal(err)
	}
	inv := mustLoadOutput(t, string(b))
	if len(inv.Subscriptions) != 1 || inv.Subscriptions[0].Name != "example.test" || inv.Subscriptions[0].Archive != nil {
		t.Fatalf("subscriptions %+v", inv.Subscriptions)
	}
	if len(inv.HoldsBlocked()) != 1 {
		t.Errorf("HoldsBlocked = %+v", inv.HoldsBlocked())
	}
	for _, guid := range []string{guidExample, guidShop} {
		if listed, offBy, known := inv.LiveDomain(guid); listed || offBy != nil || known {
			t.Errorf("LiveDomain(%s) = listed %v offBy %v known %v", guid, listed, offBy, known)
		}
	}
	// The same line under the subscription's own name blocks nothing (the
	// core takes it to be about that subscription's archive object), which
	// is why the extension leaves the name empty.
	named := strings.Replace(string(b), `"name": "",`, `"name": "example.test",`, 1)
	if named == string(b) {
		t.Fatal("the fixture has no line without a name")
	}
	if inv := mustLoadOutput(t, named); len(inv.HoldsBlocked()) != 0 {
		t.Errorf("a line named after the listed subscription blocks: %+v", inv.HoldsBlocked())
	}
}
