package migrations

import (
	"context"

	mongodb "github.com/reusserdesign/laravel-go-mongodb"
)

// The stores expire documents themselves; TTL indexes let the server delete
// the expired ones too.
func createSessionAndCacheTTLIndexes(ctx context.Context) error {
	m := mongodb.From(ctx)
	if err := m.CacheStore().CreateTTLIndexes(ctx); err != nil {
		return err
	}

	return m.SessionStore(0).CreateTTLIndex(ctx)
}
