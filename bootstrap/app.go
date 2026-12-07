package bootstrap

import (
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/web"

	mongodb "github.com/reusserdesign/laravel-go-mongodb"

	"app/commands"
	"app/database/migrations"
	"app/database/seeders"
	"app/jobs"
	"app/listeners"
	"app/mails"
	"app/models"
	"app/providers"
	"app/resources"
	"app/routes"
	"app/services"
)

func Options() laravel.Options {
	return laravel.Options{
		Packages: []laravel.Package{Mongo()},

		Register: func(app *laravel.Registrar) error {
			app.Mailer("smtp", mails.SMTP{Addr: app.Env().String("MAIL_HOST", "127.0.0.1") + ":" + app.Env().String("MAIL_PORT", "1026")})

			return nil
		},

		Routes: laravel.Routes{
			Web:      routes.Web,
			API:      routes.API,
			Channels: routes.Channels,
			Health:   "/up",
		},
		Middleware: func(m *laravel.Middleware, cfg *config.Config) {
			m.Web.Append(auth.Session[models.User]{})

			m.Web.Append(inertia.Middleware{
				Share:     share,
				ErrorPage: "Error",
			})
		},
		Users: []laravel.UserProvider{laravel.Users[models.User](providers.Users{})},
		Views: resources.Views,

		// No SQL driver: every collection lives in MongoDB (docs/decisions/0001).
		Seeders: seeders.All,

		Commands:  commands.All,
		Schedule:  commands.Schedule,
		Listeners: listeners.All,
		Jobs:      jobs.All,

		Services: laravel.BuildServices(services.New),
	}
}

// Mongo is the MongoDB package with the application's migrations. Tests pass
// mongodbtest.Memory() to keep the databases in memory.
func Mongo(configure ...func(cfg *mongodb.Config)) *mongodb.Mongo {
	return mongodb.New(append([]func(cfg *mongodb.Config){func(cfg *mongodb.Config) {
		cfg.Migrations = migrations.All
	}}, configure...)...)
}

func share(r *web.Request) (inertia.Props, error) {
	return inertia.Props{
		"name":   config.From(r).App.Name,
		"status": r.Session().Get("status"),
	}, nil
}
