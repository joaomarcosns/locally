// Package migrations holds the MongoDB migrations that `laravel mongodb:migrate`
// runs in name order. The framework's own `migrate` command targets SQL and is
// not used: Locally stores everything in MongoDB.
package migrations

import mongodb "github.com/reusserdesign/laravel-go-mongodb"

var All = []mongodb.Migration{
	{Name: "2026_12_07_000000_create_users_collection", Run: createUsersCollection},
	{Name: "2026_12_07_000001_create_session_and_cache_ttl_indexes", Run: createSessionAndCacheTTLIndexes},
}
