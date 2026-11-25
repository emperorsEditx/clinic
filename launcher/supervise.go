package main

import (
	"context"
	"time"
)

// child is a running process; proc_windows.go implements it.
type child interface {
	done() <-chan struct{}
	stop(grace time.Duration)
}

// service keeps one child process alive until its context ends.
type service struct {
	name     string
	start    func() (child, error)
	stop     func(child)
	log      func(format string, args ...any)
	minDelay time.Duration
	maxDelay time.Duration
	healthy  time.Duration // a run this long resets the delay
}

func newService(name string, log func(string, ...any), start func() (child, error), stop func(child)) *service {
	return &service{name: name, start: start, stop: stop, log: log,
		minDelay: time.Second, maxDelay: 30 * time.Second, healthy: time.Minute}
}

func (s *service) run(ctx context.Context) {
	delay := s.minDelay
	for ctx.Err() == nil {
		began := time.Now()
		c, err := s.start()
		if err != nil {
			s.log("%s could not start: %v", s.name, err)
		} else {
			select {
			case <-c.done():
				s.log("%s ended after %s", s.name, time.Since(began).Round(time.Second))
			case <-ctx.Done():
				s.stop(c)
				return
			}
		}
		if time.Since(began) >= s.healthy {
			delay = s.minDelay
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(delay):
		}
		delay = min(delay*2, s.maxDelay)
	}
}

// untilNextMinute is the wait until just after the clock's next full minute, so no scheduled minute is missed.
func untilNextMinute(now time.Time) time.Duration {
	return now.Truncate(time.Minute).Add(time.Minute + time.Second).Sub(now)
}
