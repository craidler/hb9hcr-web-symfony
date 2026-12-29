<?php

namespace App\Controller;

use App\Service\Adif\Importer;
use App\Service\Bota;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

final class AppController extends AbstractController
{
    public function __construct(
        private Bota $bota,
        private TagAwareCacheInterface $cache,
    ) {}

    #[Route('/', name: 'app_index')]
    public function index(
        Bota $bota,
        Connection $adifConnection,
        Importer $adifImporter,
    ): Response
    {
        $adifImporter->initSchema();

        $latestQsos = $adifConnection->createQueryBuilder()
            ->select('*')
            ->from('qsos')
            ->orderBy('qso_date', 'DESC')
            ->addOrderBy('time_on', 'DESC')
            ->setMaxResults(10)
            ->executeQuery()
            ->fetchAllAssociative();

        $spots = $bota->getSpots(function ($spot) {
            return 'live' == strtolower($spot->type) && 'hb9hcr' == strtolower($spot->call);
        });

        return $this->render('pages/about.html.twig', [
            'onair' => count($spots) ? array_shift($spots) : false,
            'qsos' => $latestQsos,
        ]);
    }

    #[Route('/bota', name: 'app_bota_index')]
    public function bota(
        Bota $bota,
    ): Response
    {
        return $this->render('pages/bota.html.twig', [
            'activations' => $bota->getActivations(),
            'operations' => $bota->getOperations(),
            'objects' => $bota->getObjects(),
            'awards' => $bota->getAwards(function ($award) {
                return 0 < $award->score && count($award->levels);
            }),
        ]);
    }

    #[Route('/bota/operation/{slug}', name: 'app_bota_operation')]
    public function operation(string $slug): Response
    {
        return $this->render('pages/operation.html.twig', [
            'operations' => $this->bota->getOperations(),
            'operation' => $this->bota->getOperation($slug),
        ]);
    }

    #[Route('/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_index');
        }

        return $this->render('pages/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    #[Route('/logout', name: 'app_logout')]
    public function logout(): void
    {
        throw new \LogicException('This method is intercepted by the logout key on your firewall.');
    }
    
    #[Route('/other', name: 'app_other')]
    public function other(): Response
    {
        return $this->render('pages/other.html.twig', [
        ]);
    }

    #[Route('/other/contact', name: 'app_other_contact', methods: ['POST'])]
    public function contact(
        Request $request,
        MailerInterface $mailer,
    ): Response {
        if (!$this->isCsrfTokenValid('other_contact', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $name = trim((string) $request->request->get('contact_name'));
        $senderEmail = trim((string) $request->request->get('contact_email'));
        $message = trim((string) $request->request->get('contact_message'));

        // Basic validation
        if (empty($name) || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL) || empty($message)) {
            $this->addFlash('error', 'Please fill out all fields with a valid email address.');
            return $this->redirectToRoute('app_other');
        }

        $email = (new Email())
            ->from('operator@hb9hcr.ch')    // Must match your authenticated SMTP sender
            ->replyTo($senderEmail)         // Lets you hit "Reply" directly to the user
            ->to('hb9hcr@gmail.com')
            ->subject('New Contact Form Message from ' . $name)
            ->text(sprintf(
                "Name: %s\nEmail: %s\n\nMessage:\n%s",
                $name,
                $senderEmail,
                $message
            ));

        $mailer->send($email);

        $this->addFlash('success', 'Thank you! Your message has been sent.');

        return $this->redirectToRoute('app_other');
    }
    
    #[Route('/projects', name: 'app_project_index')]
    public function projects(): Response
    {
        return $this->render('pages/projects.html.twig', [
            'projects' => include $this->getParameter('kernel.project_dir') . '/config/contents/projects.php',
        ]);
    }

    #[Route('/project/{slug}', name: 'app_project_item')]
    public function project(string $slug, SerializerInterface $serializer): Response
    {
        $bom = @file_get_contents($this->getParameter('kernel.project_dir') . "/data/{$slug}.bom.csv");
        
        if ($bom) {
            $bom = str_starts_with($bom, "\xFF\xFE") ? mb_convert_encoding(substr($bom, 2), 'UTF-8', 'UTF-16LE') : $bom;
            $bom = preg_replace('/^\xEF\xBB\xBF/', '', $bom);
            $bom = preg_replace_callback('/^[^\r\n]+/', fn($m) => strtolower($m[0]), $bom);

            $bom = $serializer->decode($bom, CsvEncoder::FORMAT, [
                CsvEncoder::DELIMITER_KEY => "\t",
            ]);
        }

        return $this->render('projects/' . $slug . '.html.twig', [
            'slug' => $slug,
            'bom' => $bom,
        ]);
    }
}
